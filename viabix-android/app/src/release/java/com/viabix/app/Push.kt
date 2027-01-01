package com.viabix.app

import android.app.*
import android.content.Context
import android.content.Intent
import android.os.Build
import androidx.core.app.NotificationCompat
import androidx.core.app.NotificationManagerCompat
import androidx.work.*
import com.google.android.gms.tasks.Tasks
import com.google.firebase.FirebaseApp
import com.google.firebase.FirebaseOptions
import com.google.firebase.messaging.*
import com.viabix.app.utils.TokenManager
import kotlinx.coroutines.*
import okhttp3.*
import okhttp3.MediaType.Companion.toMediaType
import okhttp3.RequestBody.Companion.toRequestBody
import org.json.JSONObject
import java.util.UUID
import java.util.concurrent.TimeUnit

object Push {
    private val client = OkHttpClient.Builder().followRedirects(false).callTimeout(12, TimeUnit.SECONDS).build()
    private val scope = CoroutineScope(SupervisorJob() + Dispatchers.IO)
    fun prefs(c: Context) = c.getSharedPreferences("avisos", Context.MODE_PRIVATE)
    fun enabled(c: Context) = prefs(c).getBoolean("ativo", false) &&
        NotificationManagerCompat.from(c).areNotificationsEnabled()

    @Synchronized fun initialize(c: Context) {
        val p = prefs(c)
        if (!p.contains("id")) p.edit().putString("id", UUID.randomUUID().toString()).commit()
        val config = p.getString("firebase", null) ?: return
        if (FirebaseApp.getApps(c).isEmpty()) {
            val data = JSONObject(config)
            FirebaseApp.initializeApp(c, FirebaseOptions.Builder()
                .setApplicationId(data.getString("app")).setApiKey(data.getString("key"))
                .setProjectId(data.getString("project")).setGcmSenderId(data.getString("sender")).build())
        }
    }

    fun api(jwt: String, path: String, body: JSONObject? = null): JSONObject {
        val request = Request.Builder().url(BuildConfig.API_BASE_URL + "api/" + path)
            .header("Authorization", "Bearer $jwt")
        if (body != null) request.post(body.toString().toRequestBody("application/json".toMediaType()))
        return client.newCall(request.build()).execute().use {
            if (it.code in 401..403) return JSONObject()
            check(it.isSuccessful)
            JSONObject(it.body!!.string())
        }
    }

    @Synchronized private fun advance(c: Context, jwt: String, id: Long) {
        if (enabled(c) && TokenManager(c).getTokenSync() == jwt)
            prefs(c).edit().putLong("last",maxOf(id,prefs(c).getLong("last",0))).commit()
    }

    fun collectPending(c: Context, jwt: String) {
        val p = prefs(c)
        if (!p.contains("last")) {
            val summary = api(jwt,"avisos.php?resumo=1")
            if (summary.optBoolean("success")) advance(c,jwt,summary.optLong("ultimo",0))
            return
        }
        repeat(6) {
            val last = p.getLong("last",0)
            val rows = api(jwt,"avisos.php?depois=$last").optJSONArray("itens") ?: return
            if (rows.length() == 0) return
            val batch = List(rows.length()) { rows.getJSONObject(it) }
            batch.sortedByDescending { it.getInt("prioridade") }.forEach { show(c,jwt,it) }
            advance(c,jwt,batch.last().getLong("id"))
            if (rows.length() < 15) return
        }
    }

    fun sync(c: Context): Boolean {
        if (!enabled(c)) return false
        val jwt = TokenManager(c).getTokenSync() ?: return false
        val periodic = PeriodicWorkRequestBuilder<PushWorker>(15,TimeUnit.MINUTES)
            .addTag("avisos").setInputData(workDataOf("id" to -1L))
            .setConstraints(Constraints.Builder().setRequiredNetworkType(NetworkType.CONNECTED).build())
            .setInitialDelay(15,TimeUnit.MINUTES).build()
        WorkManager.getInstance(c).enqueueUniquePeriodicWork("caixa",ExistingPeriodicWorkPolicy.KEEP,periodic)
        if (!prefs(c).contains("last")) collectPending(c,jwt)
        val config = api(jwt, "push.php").optJSONObject("firebase") ?: return false
        prefs(c).edit().putString("firebase", config.toString()).commit()
        initialize(c)
        val fcm = FirebaseMessaging.getInstance()
        fcm.isAutoInitEnabled = true
        val token = Tasks.await(fcm.token, 20, TimeUnit.SECONDS)
        if (!enabled(c) || TokenManager(c).getTokenSync() != jwt) return false
        return register(c, jwt, token, "ativar")
    }

    private fun register(c: Context, jwt: String, token: String, action: String) =
        api(jwt, "push.php", JSONObject().put("acao", action)
            .put("dispositivo", prefs(c).getString("id", null)).put("token",token)).optBoolean("success")

    @Synchronized fun logout(c: Context, jwt: String?) {
        prefs(c).edit().putBoolean("ativo",false).remove("last").remove("shown").commit()
        NotificationManagerCompat.from(c).cancelAll()
        WorkManager.getInstance(c).cancelAllWorkByTag("avisos")
        if (FirebaseApp.getApps(c).isEmpty()) return
        val fcm = FirebaseMessaging.getInstance()
        fcm.isAutoInitEnabled = false
        scope.launch {
            runCatching {
                val token = Tasks.await(fcm.token, 10, TimeUnit.SECONDS)
                if (jwt != null) register(c, jwt, token, "remover")
            }
            if (!enabled(c)) fcm.deleteToken()
        }
    }

    fun enqueue(c: Context, id: Long, high: Boolean = false) {
        if (!enabled(c)) return
        val builder = OneTimeWorkRequestBuilder<PushWorker>().addTag("avisos")
            .setInputData(workDataOf("id" to id))
            .setConstraints(Constraints.Builder().setRequiredNetworkType(NetworkType.CONNECTED).build())
        if (high) builder.setExpedited(OutOfQuotaPolicy.RUN_AS_NON_EXPEDITED_WORK_REQUEST)
        WorkManager.getInstance(c).enqueueUniqueWork("aviso-$id", ExistingWorkPolicy.KEEP, builder.build())
    }

    @Synchronized fun show(c: Context, jwt: String, item: JSONObject) {
        if (!enabled(c) || TokenManager(c).getTokenSync() != jwt) return
        val id = item.getLong("id")
        val p = prefs(c)
        val shown = p.getStringSet("shown",emptySet()).orEmpty()
        if (id <= p.getLong("last",0) || id.toString() in shown) return
        val level = item.getInt("prioridade").coerceIn(1,3)
        val label = listOf("Normal","Importante","Urgente")[level-1]
        val channel = "avisos-$level"
        val manager = c.getSystemService(NotificationManager::class.java)
        if (Build.VERSION.SDK_INT >= 26)
            manager.createNotificationChannel(NotificationChannel(channel,label,level+1))
        val open = Intent(c, MainActivity::class.java).setAction("com.viabix.app.AVISOS")
            .addFlags(Intent.FLAG_ACTIVITY_CLEAR_TOP)
        val text = item.getString("mensagem")
        val n = NotificationCompat.Builder(c,channel).setSmallIcon(R.drawable.ic_aviso)
            .setContentTitle(item.getString("titulo")).setContentText(text)
            .setStyle(NotificationCompat.BigTextStyle().bigText(text)).setSubText(label)
            .setContentIntent(PendingIntent.getActivity(c,0,open,PendingIntent.FLAG_IMMUTABLE))
            .setPriority(level-2).setVisibility(NotificationCompat.VISIBILITY_PRIVATE)
            .setOnlyAlertOnce(true).setAutoCancel(true)
            .setTimeoutAfter((item.getLong("expira")*1000-System.currentTimeMillis()).coerceAtLeast(1))
        if (Build.VERSION.SDK_INT < 26 && level >= 2) n.setDefaults(Notification.DEFAULT_ALL)
        manager.notify(id.toString(),1,n.build())
        val recent = (shown + id.toString()).sortedByDescending { it.toLong() }.take(128).toSet()
        p.edit().putStringSet("shown",recent).apply()
    }
}

class ViaMessaging : FirebaseMessagingService() {
    override fun onNewToken(token: String) = Push.enqueue(this,0)
    override fun onMessageReceived(message: RemoteMessage) {
        val id = message.data["aviso"]?.toLongOrNull() ?: return
        if (id > 0) Push.enqueue(this,id,Build.VERSION.SDK_INT >= 31 && message.priority == RemoteMessage.PRIORITY_HIGH)
    }
}

class PushWorker(c: Context, params: WorkerParameters) : CoroutineWorker(c,params) {
    override suspend fun doWork(): Result = withContext(Dispatchers.IO) {
        val c = applicationContext
        val jwt = TokenManager(c).getToken() ?: return@withContext Result.success()
        if (!Push.enabled(c)) return@withContext Result.success()
        val id = inputData.getLong("id",0)
        try {
            if (id == -1L) {
                Push.collectPending(c,jwt)
                if (FirebaseApp.getApps(c).isEmpty()) Push.sync(c)
            } else if (id == 0L) Push.sync(c) else {
                val result = Push.api(jwt, "avisos.php?pendentes=1&aviso=$id")
                val item = result.optJSONArray("itens")?.optJSONObject(0)
                if (item?.getLong("id") == id && item.isNull("lido")) Push.show(c,jwt,item)
            }
            Result.success()
        } catch (e: Exception) {
            if (runAttemptCount < 5) Result.retry() else Result.failure()
        }
    }
}
