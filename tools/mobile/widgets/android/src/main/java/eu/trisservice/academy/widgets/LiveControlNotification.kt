package eu.trisservice.academy.widgets

import android.Manifest
import android.app.Notification
import android.app.NotificationChannel
import android.app.NotificationManager
import android.app.PendingIntent
import android.content.BroadcastReceiver
import android.content.Context
import android.content.Intent
import android.content.pm.PackageManager
import android.os.Build
import android.os.Bundle
import android.os.SystemClock

/**
 * DEV-only projection of the existing Focus V2 transfer queue.
 * This is not a transfer service and must never mutate or retry uploads.
 * No employee, apartment, file names or credentials enter notification extras.
 */
object LiveControlNotification {
    private const val CHANNEL = "tris_control_transfers_v1"
    private const val ID = 73102
    internal const val DISMISS = "eu.trisservice.academy.dev.DISMISS_TRANSFER"
    private var suppressed = false
    private var batch = ""
    private var lastKey = ""
    private var lastAt = 0L

    @JvmStatic @Synchronized fun clear(context: Context) {
        context.getSystemService(NotificationManager::class.java)?.cancel(ID)
        batch = ""
        suppressed = false
        lastKey = ""
        lastAt = 0L
    }

    @Synchronized internal fun dismiss(context: Context, token: String?) {
        if (token != null && token == batch) {
            suppressed = true
            context.getSystemService(NotificationManager::class.java)?.cancel(ID)
        }
    }

    @JvmStatic @Synchronized fun update(context: Context, token: String, pending: Int, failed: Int, percent: Int, online: Boolean) {
        if (context.packageName != "eu.trisservice.academy.dev" || Build.VERSION.SDK_INT < 26) return
        if (!token.matches(Regex("[a-zA-Z0-9-]{1,64}")) || pending !in 0..1000 || failed !in 0..1000 || percent !in 0..99) return
        if (pending == 0 && failed == 0) { if (batch == token) clear(context); return }
        if (batch != token) {
            clear(context)
            batch = token
        }
        if (suppressed) return
        if (Build.VERSION.SDK_INT >= 33 && context.checkSelfPermission(Manifest.permission.POST_NOTIFICATIONS) != PackageManager.PERMISSION_GRANTED) return
        val manager = context.getSystemService(NotificationManager::class.java) ?: return
        if (!manager.areNotificationsEnabled()) return
        val now = SystemClock.elapsedRealtime()
        val key = "$pending:$failed:$percent:$online"
        // Never enqueue a background loop. The UI calls on true queue changes.
        if (lastKey == key && now-lastAt < 30_000L) return
        val previousState = lastKey.substringBeforeLast(':').substringBeforeLast(':')
        val nextState = "$pending:$failed"
        if (previousState == nextState && lastKey.endsWith(":$online") && now-lastAt < 1_000L) return
        val launch = context.packageManager.getLaunchIntentForPackage(context.packageName) ?: return
        launch.addFlags(Intent.FLAG_ACTIVITY_NEW_TASK or Intent.FLAG_ACTIVITY_CLEAR_TOP or Intent.FLAG_ACTIVITY_SINGLE_TOP)
        val open = PendingIntent.getActivity(context,ID,launch,PendingIntent.FLAG_IMMUTABLE or PendingIntent.FLAG_UPDATE_CURRENT)
        val dismiss = Intent(context,LiveControlDismissReceiver::class.java).setAction(DISMISS)
            .putExtra("batch",token)
        val deleted = PendingIntent.getBroadcast(context,ID,dismiss,PendingIntent.FLAG_IMMUTABLE or PendingIntent.FLAG_UPDATE_CURRENT)
        manager.createNotificationChannel(NotificationChannel(CHANNEL,"Загрузка контроля",NotificationManager.IMPORTANCE_LOW).apply {
            description = "Прогресс отправки фото и видео"
            setShowBadge(false)
        })
        val active = pending > 0 && online
        val title = when {
            failed > 0 -> "Есть незагруженные материалы"
            !online -> "Ожидание сети"
            else -> "Загрузка материалов контроля"
        }
        val text = when {
            failed > 0 -> "Требуют внимания: $failed"
            !online -> "Осталось файлов: $pending"
            else -> "Осталось файлов: $pending · $percent%"
        }
        val builder = Notification.Builder(context,CHANNEL)
            .setSmallIcon(R.drawable.tris_live_upload)
            .setContentTitle(title).setContentText(text)
            .setContentIntent(open).setDeleteIntent(deleted)
            .setOnlyAlertOnce(true).setShowWhen(false)
            .setVisibility(Notification.VISIBILITY_SECRET)
            .setOngoing(active)
            .setTimeoutAfter(120_000L)
            .addAction(Notification.Action.Builder(null,"Открыть TRIS",open).build())
        if (active) {
            if (Build.VERSION.SDK_INT >= 36) {
                builder.setStyle(Notification.ProgressStyle().setProgress(percent))
                    .addExtras(Bundle().apply {
                        // The public Builder setter was added in API 36.1.
                        // Use the documented extras key with the existing SDK 36.
                        putBoolean("android.requestPromotedOngoing", true)
                    })
                    .setShortCriticalText("$percent%")
            } else builder.setProgress(100,percent,false)
        }
        manager.notify(ID,builder.build())
        lastKey = key
        lastAt = now
    }
}

class LiveControlDismissReceiver : BroadcastReceiver() {
    override fun onReceive(context: Context, intent: Intent) {
        if (intent.action == LiveControlNotification.DISMISS) {
            LiveControlNotification.dismiss(context,intent.getStringExtra("batch"))
        }
    }
}
