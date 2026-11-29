package com.kmcastillo.inventory;

import android.Manifest;
import android.annotation.SuppressLint;
import android.app.Activity;
import android.app.NotificationChannel;
import android.app.NotificationManager;
import android.app.PendingIntent;
import android.content.Context;
import android.content.Intent;
import android.content.SharedPreferences;
import android.content.pm.PackageManager;
import android.graphics.Bitmap;
import android.graphics.BitmapFactory;
import android.hardware.biometrics.BiometricPrompt;
import android.net.Uri;
import android.os.Build;
import android.os.Bundle;
import android.os.CancellationSignal;
import android.provider.MediaStore;
import android.util.Base64;
import android.webkit.CookieManager;
import android.webkit.JavascriptInterface;
import android.webkit.PermissionRequest;
import android.webkit.ValueCallback;
import android.webkit.WebChromeClient;
import android.webkit.WebResourceRequest;
import android.webkit.WebSettings;
import android.webkit.WebView;
import android.webkit.WebViewClient;

import androidx.appcompat.app.AppCompatActivity;
import androidx.core.app.ActivityCompat;
import androidx.core.app.NotificationCompat;
import androidx.core.content.ContextCompat;
import androidx.core.content.FileProvider;

import java.io.ByteArrayOutputStream;
import java.io.File;
import java.io.InputStream;
import java.util.concurrent.Executor;

public class MainActivity extends AppCompatActivity {

    private static final int REQ_FILE_CHOOSER = 1001;
    private static final int REQ_DIRECT_CAMERA = 1002;
    private static final int REQ_PERMISSIONS = 1003;
    private static final String NOTIF_CHANNEL_ID = "kmc_inventory_alerts";
    private static final String PREFS_NAME = "kmc_biometric_vault";

    private WebView webView;
    private ValueCallback<Uri[]> filePathCallback;
    private Uri cameraPhotoUri;

    @SuppressLint("SetJavaScriptEnabled")
    @Override
    protected void onCreate(Bundle savedInstanceState) {
        super.onCreate(savedInstanceState);

        createNotificationChannel();
        requestInitialPermissions();
        BackgroundAlertJobService.schedule(this);

        webView = new WebView(this);
        setContentView(webView);

        CookieManager cookieManager = CookieManager.getInstance();
        cookieManager.setAcceptCookie(true);
        cookieManager.setAcceptThirdPartyCookies(webView, true);

        WebSettings settings = webView.getSettings();
        settings.setJavaScriptEnabled(true);
        settings.setDomStorageEnabled(true);
        settings.setDatabaseEnabled(true);
        settings.setAllowFileAccess(true);
        settings.setAllowContentAccess(true);
        settings.setMediaPlaybackRequiresUserGesture(false);
        settings.setSupportZoom(false);
        settings.setUserAgentString(settings.getUserAgentString() + " KMCInventoryApp/2.0");

        webView.addJavascriptInterface(new KMCJavaScriptBridge(), "KMCAndroid");

        webView.setWebViewClient(new WebViewClient() {
            @Override
            public boolean shouldOverrideUrlLoading(WebView view, WebResourceRequest request) {
                view.loadUrl(request.getUrl().toString());
                return true;
            }

            @Override
            public void onPageFinished(WebView view, String url) {
                super.onPageFinished(view, url);
                CookieManager.getInstance().flush();
                SharedPreferences prefs = getSharedPreferences(PREFS_NAME, Context.MODE_PRIVATE);
                String token = prefs.getString("bio_token", "");
                if (url != null && url.contains("login.php") && token != null && !token.isEmpty()) {
                    runOnUiThread(() -> view.evaluateJavascript(
                            "if(typeof triggerBiometricLogin === 'function') { setTimeout(triggerBiometricLogin, 500); }",
                            null
                    ));
                }
            }
        });

        webView.setWebChromeClient(new WebChromeClient() {
            @Override
            public void onPermissionRequest(final PermissionRequest request) {
                runOnUiThread(() -> request.grant(request.getResources()));
            }

            // Handles <input type="file" accept="image/*" capture="environment"> & Gallery Uploads on Stock In/Out
            @Override
            public boolean onShowFileChooser(WebView webView, ValueCallback<Uri[]> filePathCallback, FileChooserParams fileChooserParams) {
                if (MainActivity.this.filePathCallback != null) {
                    MainActivity.this.filePathCallback.onReceiveValue(null);
                }
                MainActivity.this.filePathCallback = filePathCallback;

                if (ContextCompat.checkSelfPermission(MainActivity.this, Manifest.permission.CAMERA) != PackageManager.PERMISSION_GRANTED) {
                    ActivityCompat.requestPermissions(MainActivity.this, new String[]{Manifest.permission.CAMERA}, REQ_PERMISSIONS);
                }

                Intent takePictureIntent = new Intent(MediaStore.ACTION_IMAGE_CAPTURE);
                try {
                    File photoFile = File.createTempFile("kmc_stock_" + System.currentTimeMillis(), ".jpg", getCacheDir());
                    cameraPhotoUri = FileProvider.getUriForFile(
                            MainActivity.this,
                            getApplicationContext().getPackageName() + ".fileprovider",
                            photoFile
                    );
                    takePictureIntent.putExtra(MediaStore.EXTRA_OUTPUT, cameraPhotoUri);
                    takePictureIntent.addFlags(Intent.FLAG_GRANT_WRITE_URI_PERMISSION | Intent.FLAG_GRANT_READ_URI_PERMISSION);
                } catch (Exception e) {
                    cameraPhotoUri = null;
                }

                if (fileChooserParams.isCaptureEnabled() && cameraPhotoUri != null) {
                    startActivityForResult(takePictureIntent, REQ_FILE_CHOOSER);
                    return true;
                }

                Intent contentSelectionIntent = new Intent(Intent.ACTION_GET_CONTENT);
                contentSelectionIntent.addCategory(Intent.CATEGORY_OPENABLE);
                contentSelectionIntent.setType("image/*");

                Intent chooserIntent = new Intent(Intent.ACTION_CHOOSER);
                chooserIntent.putExtra(Intent.EXTRA_INTENT, contentSelectionIntent);
                chooserIntent.putExtra(Intent.EXTRA_TITLE, "Select or Capture Receipt Photo");
                if (cameraPhotoUri != null) {
                    chooserIntent.putExtra(Intent.EXTRA_INITIAL_INTENTS, new Intent[]{takePictureIntent});
                }

                startActivityForResult(chooserIntent, REQ_FILE_CHOOSER);
                return true;
            }
        });

        String targetUrl = getIntent() != null ? getIntent().getStringExtra("target_url") : null;
        if (targetUrl != null && !targetUrl.isEmpty()) {
            webView.loadUrl(targetUrl);
        } else {
            webView.loadUrl(BuildConfig.START_URL);
        }
    }

    @Override
    protected void onNewIntent(Intent intent) {
        super.onNewIntent(intent);
        if (intent != null && intent.hasExtra("target_url")) {
            String targetUrl = intent.getStringExtra("target_url");
            if (targetUrl != null && webView != null) {
                String base = BuildConfig.START_URL.replaceAll("login\\.php.*$", "");
                if (!targetUrl.startsWith("http")) {
                    targetUrl = base + targetUrl;
                }
                webView.loadUrl(targetUrl);
            }
        }
    }

    @Override
    protected void onStop() {
        super.onStop();
        try {
            BackgroundAlertJobService.schedule(this);
        } catch (Exception ignored) {}
    }

    private void requestInitialPermissions() {
        if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.TIRAMISU) {
            if (ContextCompat.checkSelfPermission(this, Manifest.permission.POST_NOTIFICATIONS) != PackageManager.PERMISSION_GRANTED ||
                ContextCompat.checkSelfPermission(this, Manifest.permission.CAMERA) != PackageManager.PERMISSION_GRANTED) {
                ActivityCompat.requestPermissions(this, new String[]{
                        Manifest.permission.POST_NOTIFICATIONS,
                        Manifest.permission.CAMERA
                }, REQ_PERMISSIONS);
            }
        } else if (ContextCompat.checkSelfPermission(this, Manifest.permission.CAMERA) != PackageManager.PERMISSION_GRANTED) {
            ActivityCompat.requestPermissions(this, new String[]{Manifest.permission.CAMERA}, REQ_PERMISSIONS);
        }
    }

    private void createNotificationChannel() {
        if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.O) {
            NotificationChannel channel = new NotificationChannel(
                    NOTIF_CHANNEL_ID,
                    "KM Castillo Inventory Alerts",
                    NotificationManager.IMPORTANCE_HIGH
            );
            channel.setDescription("Stock In/Out, Transfers, and Adjustment Approval notifications");
            channel.enableVibration(true);
            NotificationManager manager = getSystemService(NotificationManager.class);
            if (manager != null) {
                manager.createNotificationChannel(channel);
            }
        }
    }

    @Override
    protected void onActivityResult(int requestCode, int resultCode, Intent data) {
        super.onActivityResult(requestCode, resultCode, data);

        if (requestCode == REQ_FILE_CHOOSER) {
            if (filePathCallback == null) return;
            Uri[] results = null;
            if (resultCode == Activity.RESULT_OK) {
                if (data != null && data.getData() != null) {
                    results = new Uri[]{data.getData()};
                } else if (cameraPhotoUri != null) {
                    results = new Uri[]{cameraPhotoUri};
                }
            }
            filePathCallback.onReceiveValue(results);
            filePathCallback = null;
        } else if (requestCode == REQ_DIRECT_CAMERA) {
            if (resultCode == Activity.RESULT_OK && cameraPhotoUri != null) {
                try (InputStream is = getContentResolver().openInputStream(cameraPhotoUri)) {
                    Bitmap bmp = BitmapFactory.decodeStream(is);
                    if (bmp != null) {
                        int maxDim = 1280;
                        int w = bmp.getWidth();
                        int h = bmp.getHeight();
                        if (w > maxDim || h > maxDim) {
                            float ratio = Math.min((float) maxDim / w, (float) maxDim / h);
                            w = Math.max(1, Math.round(w * ratio));
                            h = Math.max(1, Math.round(h * ratio));
                            bmp = Bitmap.createScaledBitmap(bmp, w, h, true);
                        }
                        ByteArrayOutputStream baos = new ByteArrayOutputStream();
                        bmp.compress(Bitmap.CompressFormat.JPEG, 78, baos);
                        String b64 = Base64.encodeToString(baos.toByteArray(), Base64.NO_WRAP);
                        final String dataUrl = "data:image/jpeg;base64," + b64;
                        runOnUiThread(() -> webView.evaluateJavascript(
                                "if(window.onKMCCameraPhotoCaptured) window.onKMCCameraPhotoCaptured(" + org.json.JSONObject.quote(dataUrl) + ", 'Camera Photo');",
                                null
                        ));
                    }
                } catch (Exception ignored) {}
            }
        }
    }

    @Override
    public void onBackPressed() {
        if (webView != null && webView.canGoBack()) {
            webView.goBack();
        } else {
            super.onBackPressed();
        }
    }

    public class KMCJavaScriptBridge {

        // 1. Mobile & Tablet Native Notification Bridge
        @JavascriptInterface
        public void showNotification(String title, String message, String targetUrl) {
            Intent intent = new Intent(MainActivity.this, MainActivity.class);
            intent.setFlags(Intent.FLAG_ACTIVITY_SINGLE_TOP | Intent.FLAG_ACTIVITY_CLEAR_TOP);
            if (targetUrl != null) {
                intent.putExtra("target_url", targetUrl);
            }
            PendingIntent pendingIntent = PendingIntent.getActivity(
                    MainActivity.this,
                    (int) (System.currentTimeMillis() & 0xfffffff),
                    intent,
                    PendingIntent.FLAG_UPDATE_CURRENT | PendingIntent.FLAG_IMMUTABLE
            );

            Bitmap largeLogo = BitmapFactory.decodeResource(getResources(), R.drawable.app_logo);
            NotificationCompat.Builder builder = new NotificationCompat.Builder(MainActivity.this, NOTIF_CHANNEL_ID)
                    .setSmallIcon(R.drawable.app_logo)
                    .setLargeIcon(largeLogo)
                    .setContentTitle(title != null ? title : "KM Castillo Inventory")
                    .setContentText(message != null ? message : "")
                    .setStyle(new NotificationCompat.BigTextStyle().bigText(message != null ? message : ""))
                    .setPriority(NotificationCompat.PRIORITY_HIGH)
                    .setAutoCancel(true)
                    .setContentIntent(pendingIntent);

            NotificationManager manager = (NotificationManager) getSystemService(Context.NOTIFICATION_SERVICE);
            if (manager != null) {
                manager.notify((int) (System.currentTimeMillis() & 0xfffffff), builder.build());
            }
        }

        @JavascriptInterface
        public void requestNotificationPermission() {
            runOnUiThread(MainActivity.this::requestInitialPermissions);
        }

        @JavascriptInterface
        public String getDeviceId() {
            SharedPreferences prefs = getSharedPreferences(PREFS_NAME, Context.MODE_PRIVATE);
            String deviceId = prefs.getString("device_id", "");
            if (deviceId == null || deviceId.isEmpty()) {
                deviceId = "apk_" + java.util.UUID.randomUUID().toString().replace("-", "").substring(0, 16);
                prefs.edit().putString("device_id", deviceId).apply();
            }
            return deviceId;
        }

        @JavascriptInterface
        public void registerAdminAlerts(boolean enable) {
            SharedPreferences prefs = getSharedPreferences(PREFS_NAME, Context.MODE_PRIVATE);
            prefs.edit().putBoolean("admin_alerts_enabled", enable).apply();
            if (enable) {
                BackgroundAlertJobService.schedule(MainActivity.this);
            }
        }

        // 2. Direct Camera Capture on Stock In / Stock Out
        @JavascriptInterface
        public void captureCameraPhoto() {
            runOnUiThread(() -> {
                if (ContextCompat.checkSelfPermission(MainActivity.this, Manifest.permission.CAMERA) != PackageManager.PERMISSION_GRANTED) {
                    ActivityCompat.requestPermissions(MainActivity.this, new String[]{Manifest.permission.CAMERA}, REQ_PERMISSIONS);
                    return;
                }
                try {
                    Intent takePictureIntent = new Intent(MediaStore.ACTION_IMAGE_CAPTURE);
                    File photoFile = File.createTempFile("kmc_direct_" + System.currentTimeMillis(), ".jpg", getCacheDir());
                    cameraPhotoUri = FileProvider.getUriForFile(
                            MainActivity.this,
                            getApplicationContext().getPackageName() + ".fileprovider",
                            photoFile
                    );
                    takePictureIntent.putExtra(MediaStore.EXTRA_OUTPUT, cameraPhotoUri);
                    takePictureIntent.addFlags(Intent.FLAG_GRANT_WRITE_URI_PERMISSION | Intent.FLAG_GRANT_READ_URI_PERMISSION);
                    startActivityForResult(takePictureIntent, REQ_DIRECT_CAMERA);
                } catch (Exception ignored) {}
            });
        }

        // 3. Biometric Login Vault (Fingerprint & Face Unlock on Mobile / Tablet)
        @JavascriptInterface
        public void saveBiometricCredentials(String username, String deviceId, String bioToken) {
            SharedPreferences prefs = getSharedPreferences(PREFS_NAME, Context.MODE_PRIVATE);
            prefs.edit()
                    .putString("username", username)
                    .putString("device_id", deviceId)
                    .putString("bio_token", bioToken)
                    .apply();
        }

        @JavascriptInterface
        public boolean hasBiometricToken() {
            SharedPreferences prefs = getSharedPreferences(PREFS_NAME, Context.MODE_PRIVATE);
            String token = prefs.getString("bio_token", "");
            return token != null && !token.isEmpty();
        }

        @JavascriptInterface
        public void promptBiometricLogin() {
            runOnUiThread(() -> {
                SharedPreferences prefs = getSharedPreferences(PREFS_NAME, Context.MODE_PRIVATE);
                final String savedUser = prefs.getString("username", "");
                final String savedDevice = prefs.getString("device_id", "");
                final String savedToken = prefs.getString("bio_token", "");

                if (savedToken == null || savedToken.isEmpty()) {
                    webView.evaluateJavascript(
                            "if(window.onKMCBiometricError) window.onKMCBiometricError('To enable Fingerprint / Face Login: sign in once with your username & password with \"Enable Biometric Login\" checked.');",
                            null
                    );
                    return;
                }

                if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.P) {
                    Executor executor = ContextCompat.getMainExecutor(MainActivity.this);
                    BiometricPrompt.Builder builder = new BiometricPrompt.Builder(MainActivity.this)
                            .setTitle("KM Castillo Inventory Sign In")
                            .setSubtitle("Sign in as " + savedUser + " using Fingerprint or Face");

                    if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.Q) {
                        builder.setDeviceCredentialAllowed(true);
                        builder.setConfirmationRequired(false);
                    } else {
                        builder.setNegativeButton("Use Password", executor, (dialog, which) -> {});
                    }

                    BiometricPrompt biometricPrompt = builder.build();
                    CancellationSignal cancellationSignal = new CancellationSignal();
                    biometricPrompt.authenticate(cancellationSignal, executor, new BiometricPrompt.AuthenticationCallback() {
                        @Override
                        public void onAuthenticationSucceeded(BiometricPrompt.AuthenticationResult result) {
                            super.onAuthenticationSucceeded(result);
                            String js = "if(window.onKMCBiometricSuccess) window.onKMCBiometricSuccess("
                                    + org.json.JSONObject.quote(savedUser) + ","
                                    + org.json.JSONObject.quote(savedDevice) + ","
                                    + org.json.JSONObject.quote(savedToken) + ");";
                            webView.evaluateJavascript(js, null);
                        }

                        @Override
                        public void onAuthenticationError(int errorCode, CharSequence errString) {
                            super.onAuthenticationError(errorCode, errString);
                            webView.evaluateJavascript(
                                    "if(window.onKMCBiometricError) window.onKMCBiometricError(" + org.json.JSONObject.quote(errString.toString()) + ");",
                                    null
                            );
                        }
                    });
                }
            });
        }
    }
}
