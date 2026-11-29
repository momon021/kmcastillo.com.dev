package com.kmcastillo.inventory;

import android.content.BroadcastReceiver;
import android.content.Context;
import android.content.Intent;

/**
 * Ensures Background Alert Job is scheduled automatically
 * after phone reboot or application update.
 */
public class BootReceiver extends BroadcastReceiver {
    @Override
    public void onReceive(Context context, Intent intent) {
        if (intent != null) {
            String action = intent.getAction();
            if (Intent.ACTION_BOOT_COMPLETED.equals(action) || 
                Intent.ACTION_MY_PACKAGE_REPLACED.equals(action)) {
                BackgroundAlertJobService.schedule(context);
            }
        }
    }
}
