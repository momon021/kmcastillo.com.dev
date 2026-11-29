package com.kmcastillo.inventory;

import android.app.NotificationChannel;
import android.app.NotificationManager;
import android.app.PendingIntent;
import android.app.job.JobInfo;
import android.app.job.JobParameters;
import android.app.job.JobScheduler;
import android.app.job.JobService;
import android.content.ComponentName;
import android.content.Context;
import android.content.Intent;
import android.content.SharedPreferences;
import android.graphics.Bitmap;
import android.graphics.BitmapFactory;
import android.os.Build;
import android.util.Log;

import androidx.core.app.NotificationCompat;

import org.json.JSONObject;

import java.io.BufferedReader;
import java.io.InputStreamReader;
import java.net.HttpURLConnection;
import java.net.URL;
import java.util.UUID;
import java.util.concurrent.ExecutorService;
import java.util.concurrent.Executors;

/**
 * KM Castillo Background Alert Service
 * Checks for Pending Transfers, Adjustments, and Stock Alerts
 * even when the app is completely closed or not logged in.
 */
public class BackgroundAlertJobService extends JobService {

    private static final String TAG = "KMCAlertJobService";
    private static final int JOB_ID = 8821;
    private static final String PREFS_NAME = "kmc_biometric_vault";
    private static final String NOTIF_CHANNEL_ID = "kmc_inventory_alerts";

    private final ExecutorService executor = Executors.newSingleThreadExecutor();

    public static void schedule(Context context) {
        try {
            ComponentName componentName = new ComponentName(context, BackgroundAlertJobService.class);
            JobScheduler jobScheduler = (JobScheduler) context.getSystemService(Context.JOB_SCHEDULER_SERVICE);
            if (jobScheduler == null) return;

            // 1. One-shot fast check (runs ~10-20 seconds after app closes or switches)
            JobInfo fastJob = new JobInfo.Builder(JOB_ID + 1, componentName)
                    .setMinimumLatency(10 * 1000)
                    .setOverrideDeadline(30 * 1000)
                    .setRequiredNetworkType(JobInfo.NETWORK_TYPE_ANY)
                    .build();
            jobScheduler.schedule(fastJob);

            // 2. Periodic background check (every 15 minutes, persistent across reboots)
            JobInfo periodicJob = new JobInfo.Builder(JOB_ID, componentName)
                    .setPeriodic(15 * 60 * 1000)
                    .setRequiredNetworkType(JobInfo.NETWORK_TYPE_ANY)
                    .setPersisted(true)
                    .build();
            jobScheduler.schedule(periodicJob);
            Log.d(TAG, "Background alert jobs (fast + periodic) scheduled successfully.");
        } catch (Exception e) {
            Log.e(TAG, "Failed to schedule job", e);
        }
    }

    @Override
    public boolean onStartJob(JobParameters params) {
        executor.execute(() -> {
            try {
                checkForAdminAlerts();
            } catch (Exception e) {
                Log.e(TAG, "Error in background alert check", e);
            } finally {
                jobFinished(params, false);
            }
        });
        return true;
    }

    @Override
    public boolean onStopJob(JobParameters params) {
        return true; // Reschedule if aborted
    }

    private void checkForAdminAlerts() {
        SharedPreferences prefs = getSharedPreferences(PREFS_NAME, Context.MODE_PRIVATE);
        String deviceId = prefs.getString("device_id", "");
        if (deviceId == null || deviceId.isEmpty()) {
            deviceId = "apk_" + UUID.randomUUID().toString().replace("-", "").substring(0, 16);
            prefs.edit().putString("device_id", deviceId).apply();
        }

        String baseUrl = BuildConfig.START_URL.replaceAll("login\\.php.*$", "");
        String checkUrl = baseUrl + "index.php?admin_bg_alerts=1&device_id=" + deviceId;

        HttpURLConnection conn = null;
        try {
            URL url = new URL(checkUrl);
            conn = (HttpURLConnection) url.openConnection();
            conn.setRequestMethod("GET");
            conn.setConnectTimeout(12000);
            conn.setReadTimeout(12000);
            conn.setRequestProperty("User-Agent", "KMCInventoryApp/2.0 BackgroundAlert");
            conn.setRequestProperty("Accept", "application/json");

            int responseCode = conn.getResponseCode();
            if (responseCode == 200) {
                BufferedReader reader = new BufferedReader(new InputStreamReader(conn.getInputStream()));
                StringBuilder sb = new StringBuilder();
                String line;
                while ((line = reader.readLine()) != null) {
                    sb.append(line);
                }
                reader.close();

                JSONObject json = new JSONObject(sb.toString());
                if (json.optBoolean("success", false)) {
                    int actionCount = json.optInt("total_action_needed", 0);
                    JSONObject alert = json.optJSONObject("latest_alert");

                    if (actionCount > 0 && alert != null) {
                        long alertTs = alert.optLong("timestamp", 0);
                        long lastSeenTs = prefs.getLong("last_seen_alert_ts", 0);

                        // Only notify if there is a new alert timestamp
                        if (alertTs > lastSeenTs) {
                            String title = alert.optString("title", "KM Castillo • Admin Action Required");
                            String message = alert.optString("message", "You have " + actionCount + " pending approvals awaiting review.");
                            String targetUrl = alert.optString("url", "index.php?page=transfers");

                            showSystemNotification(title, message, targetUrl);

                            // Save latest alert timestamp so we do not notify multiple times for same event
                            prefs.edit().putLong("last_seen_alert_ts", alertTs).apply();
                        }
                    }
                }
            }
        } catch (Exception e) {
            Log.e(TAG, "Failed fetching admin background alerts", e);
        } finally {
            if (conn != null) {
                conn.disconnect();
            }
        }
    }

    private void showSystemNotification(String title, String message, String targetUrl) {
        ensureNotificationChannel();

        Intent intent = new Intent(this, MainActivity.class);
        intent.setFlags(Intent.FLAG_ACTIVITY_SINGLE_TOP | Intent.FLAG_ACTIVITY_CLEAR_TOP);
        if (targetUrl != null && !targetUrl.isEmpty()) {
            intent.putExtra("target_url", targetUrl);
        }

        PendingIntent pendingIntent = PendingIntent.getActivity(
                this,
                (int) (System.currentTimeMillis() & 0xfffffff),
                intent,
                PendingIntent.FLAG_UPDATE_CURRENT | PendingIntent.FLAG_IMMUTABLE
        );

        Bitmap largeLogo = BitmapFactory.decodeResource(getResources(), R.drawable.app_logo);

        NotificationCompat.Builder builder = new NotificationCompat.Builder(this, NOTIF_CHANNEL_ID)
                .setSmallIcon(R.drawable.app_logo)
                .setLargeIcon(largeLogo)
                .setContentTitle(title)
                .setContentText(message)
                .setStyle(new NotificationCompat.BigTextStyle().bigText(message))
                .setPriority(NotificationCompat.PRIORITY_HIGH)
                .setDefaults(NotificationCompat.DEFAULT_ALL)
                .setAutoCancel(true)
                .setContentIntent(pendingIntent);

        NotificationManager manager = (NotificationManager) getSystemService(Context.NOTIFICATION_SERVICE);
        if (manager != null) {
            manager.notify(9001, builder.build());
        }
    }

    private void ensureNotificationChannel() {
        if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.O) {
            NotificationChannel channel = new NotificationChannel(
                    NOTIF_CHANNEL_ID,
                    "KM Castillo Inventory Alerts",
                    NotificationManager.IMPORTANCE_HIGH
            );
            channel.setDescription("Background Stock In/Out, Transfers, and Adjustment Approval notifications");
            channel.enableVibration(true);
            NotificationManager manager = getSystemService(NotificationManager.class);
            if (manager != null) {
                manager.createNotificationChannel(channel);
            }
        }
    }
}
