package com.viabix.app

import android.app.Activity
import android.os.Build
import androidx.activity.compose.rememberLauncherForActivityResult
import androidx.activity.result.contract.ActivityResultContracts
import androidx.compose.foundation.layout.*
import androidx.compose.foundation.lazy.LazyColumn
import androidx.compose.material.icons.Icons
import androidx.compose.material.icons.filled.Notifications
import androidx.compose.material3.*
import androidx.compose.runtime.*
import androidx.compose.ui.Modifier
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.platform.LocalContext
import androidx.compose.ui.unit.dp
import com.viabix.app.utils.TokenManager
import kotlinx.coroutines.*
import org.json.JSONObject

@Composable
fun PushBell() {
    val context = LocalContext.current
    val c = context.applicationContext
    val intent = (context as? Activity)?.intent
    var open by remember { mutableStateOf(intent?.action == "com.viabix.app.AVISOS") }
    var active by remember { mutableStateOf(Push.enabled(c)) }
    var status by remember { mutableStateOf("") }
    var items by remember { mutableStateOf(emptyList<JSONObject>()) }
    var refresh by remember { mutableStateOf(0) }
    val scope = rememberCoroutineScope()
    fun enable(allowed: Boolean) {
        Push.prefs(c).edit().putBoolean("ativo",allowed).apply()
        active = Push.enabled(c)
        if (!active) status = "Permita notificações nas configurações do Android."
    }
    val permission = rememberLauncherForActivityResult(ActivityResultContracts.RequestPermission()) { enable(it) }
    LaunchedEffect(active,open) {
        if (active) {
            status = "Conectando…"
            status = withContext(Dispatchers.IO) {
                runCatching {
                    if (Push.sync(c)) "Notificações ativadas neste celular."
                    else "Consulta periódica ativa. O envio rápido aguarda o Firebase."
                }.getOrElse {
                    Push.enqueue(c,0)
                    "Não foi possível conectar. Tentaremos novamente."
                }
            }
        }
    }
    LaunchedEffect(open,refresh) {
        if (!open) return@LaunchedEffect
        intent?.action = null
        runCatching {
            items = withContext(Dispatchers.IO) {
                val jwt = checkNotNull(TokenManager(c).getToken())
                val rows = Push.api(jwt,"avisos.php?pendentes=1").getJSONArray("itens")
                List(rows.length()) { rows.getJSONObject(it) }
            }
        }.onFailure { status = "Não foi possível consultar os avisos." }
    }
    IconButton(onClick={ open=true }) {
        Icon(Icons.Default.Notifications,contentDescription="Notificações",tint=Color.White)
    }
    if (open) AlertDialog(
        onDismissRequest={ open=false },
        title={ Text("Notificações") },
        text={
            LazyColumn(Modifier.heightIn(max=420.dp)) {
                item {
                    TextButton(onClick={
                        if (active) {
                            active=false
                            status="Notificações desativadas."
                            scope.launch { Push.logout(c,TokenManager(c).getToken()) }
                        } else if (Build.VERSION.SDK_INT >= 33)
                            permission.launch(android.Manifest.permission.POST_NOTIFICATIONS)
                        else enable(true)
                    }) { Text(if (active) "Desativar neste celular" else "Ativar neste celular") }
                    if (status.isNotBlank()) Text(status)
                    Spacer(Modifier.height(12.dp))
                    Text(if (items.isEmpty()) "Nenhum aviso pendente" else "Avisos pendentes",
                        style=MaterialTheme.typography.titleMedium)
                }
                items(items.size) { i ->
                    val item = items[i]
                    val id = item.getLong("id")
                    Divider(Modifier.padding(vertical=8.dp))
                    Text(listOf("Normal","Importante","Urgente")[item.getInt("prioridade")-1],
                        style=MaterialTheme.typography.labelMedium)
                    Text(item.getString("titulo"),style=MaterialTheme.typography.titleMedium)
                    Text(item.getString("mensagem"))
                    TextButton(onClick={
                        scope.launch {
                            runCatching {
                                withContext(Dispatchers.IO) {
                                    val jwt = checkNotNull(TokenManager(c).getToken())
                                    check(Push.api(jwt,"avisos.php",JSONObject().put("acao","ler").put("id",id)).optBoolean("success"))
                                    c.getSystemService(android.app.NotificationManager::class.java).cancel(id.toString(),1)
                                }
                                refresh++
                            }.onFailure { status="Não foi possível registrar a leitura." }
                        }
                    }) { Text("Marcar como lido") }
                }
            }
        },
        confirmButton={ TextButton(onClick={ open=false }) { Text("Fechar") } }
    )
}
