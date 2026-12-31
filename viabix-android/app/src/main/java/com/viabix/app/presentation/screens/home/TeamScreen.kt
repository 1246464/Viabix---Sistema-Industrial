package com.viabix.app.presentation.screens.home

import androidx.compose.foundation.layout.*
import androidx.compose.foundation.rememberScrollState
import androidx.compose.foundation.verticalScroll
import androidx.compose.foundation.lazy.LazyColumn
import androidx.compose.foundation.lazy.items
import androidx.compose.foundation.text.KeyboardOptions
import androidx.compose.material3.*
import androidx.compose.runtime.*
import androidx.compose.ui.Modifier
import androidx.compose.ui.text.input.KeyboardType
import androidx.compose.ui.text.input.PasswordVisualTransformation
import androidx.compose.ui.unit.dp
import com.viabix.app.BuildConfig
import com.viabix.app.data.api.*
import kotlinx.coroutines.launch
import retrofit2.Response

private val roles = linkedMapOf("visitante" to "Leitor", "usuario" to "Editor", "admin" to "Administrador")

@OptIn(ExperimentalMaterial3Api::class)
@Composable
fun TeamScreen(back: () -> Unit) {
    val api = remember { RetrofitClient.getApiService() }
    val scope = rememberCoroutineScope()
    var team by remember { mutableStateOf<TeamResponse?>(null) }
    var editing by remember { mutableStateOf<TeamEdit?>(null) }
    var message by remember { mutableStateOf("") }
    var busy by remember { mutableStateOf(false) }

    fun load(action: (suspend () -> Response<OperationResponse>)? = null) {
        if (busy) return
        busy = true
        message = ""
        scope.launch {
            try {
                if (action != null) {
                    val result = action()
                    if (result.body()?.success != true) {
                        message = result.friendlyError("Não foi possível salvar o usuário.")
                    } else {
                        editing = null
                        message = result.body()?.message ?: "Equipe atualizada."
                    }
                }
                val response = api.team()
                team = response.body()
                if (!response.isSuccessful) message = response.friendlyError("Não foi possível consultar a equipe.")
            } catch (e: Exception) {
                message = e.friendlyConnectionError("atualizar a equipe")
            } finally {
                busy = false
            }
        }
    }

    LaunchedEffect(Unit) { load() }
    LazyColumn(Modifier.fillMaxSize().imePadding(), contentPadding = PaddingValues(18.dp),
        verticalArrangement = Arrangement.spacedBy(12.dp)) {
        item {
            TextButton(onClick = back, enabled = !busy) { Text("‹ Voltar") }
            Text("Gerenciar usuários", style = MaterialTheme.typography.headlineSmall)
            team?.let {
                val q = it.quota
                Text(listOfNotNull(it.empresa, q.plan_name).joinToString(" · "))
                Text("${q.used}" + (q.limit?.let { n -> " de $n" } ?: "") + " usuários ativos")
                Text(if (q.allowed) "O administrador ocupa uma vaga." else "Sem vagas disponíveis no plano.")
            }
            if (busy) LinearProgressIndicator(Modifier.fillMaxWidth())
            if (message.isNotBlank()) Text(message, Modifier.padding(vertical = 8.dp))
            Button(enabled = !busy && team?.quota?.allowed == true, onClick = {
                message = ""
                editing = TeamEdit("", "", "visitante", "")
            }) { Text("Novo usuário") }
        }
        items(team?.usuarios.orEmpty(), key = { it.id }) { person ->
            Card(Modifier.fillMaxWidth()) {
                Column(Modifier.padding(14.dp)) {
                    Text(person.nome, style = MaterialTheme.typography.titleMedium)
                    person.email?.let { Text(it) }
                    Text((roles[person.nivel] ?: person.nivel) + if (person.ativo == 1) " · Ativo" else " · Inativo")
                    if (!person.protegido) Row {
                        TextButton(enabled = !busy, onClick = {
                            message = ""
                            editing = TeamEdit(person.nome, person.email.orEmpty(), person.nivel, "", person.id)
                        }) { Text("Editar") }
                        TextButton(enabled = !busy && (person.ativo == 1 || team?.quota?.allowed == true),
                            onClick = { load { api.changeStatus(TeamStatus(person.id, 1 - person.ativo)) } }) {
                            Text(if (person.ativo == 1) "Desativar" else "Reativar")
                        }
                    }
                }
            }
        }
    }

    editing?.let { draft ->
        AlertDialog(onDismissRequest = { if (!busy) editing = null },
            title = { Text(if (draft.id == null) "Novo usuário" else "Editar usuário") },
            text = {
                Column(Modifier.verticalScroll(rememberScrollState()), verticalArrangement = Arrangement.spacedBy(8.dp)) {
                    if (BuildConfig.HOMOLOGACAO) Text("Use somente dados fictícios.")
                    OutlinedTextField(draft.nome, { editing = draft.copy(nome = it) }, singleLine = true, label = { Text("Nome") })
                    OutlinedTextField(draft.email, { editing = draft.copy(email = it) }, singleLine = true,
                        keyboardOptions = KeyboardOptions(keyboardType = KeyboardType.Email), label = { Text("E-mail de acesso") })
                    OutlinedTextField(draft.senha, { editing = draft.copy(senha = it) }, singleLine = true,
                        visualTransformation = PasswordVisualTransformation(),
                        keyboardOptions = KeyboardOptions(keyboardType = KeyboardType.Password),
                        label = { Text(if (draft.id == null) "Senha (mínimo 8)" else "Nova senha opcional") })
                    roles.forEach { (key, label) ->
                        FilterChip(selected = draft.nivel == key, onClick = { editing = draft.copy(nivel = key) },
                            label = { Text(label) })
                    }
                    if (message.isNotBlank()) Text(message, color = MaterialTheme.colorScheme.error)
                }
            },
            confirmButton = {
                TextButton(enabled = !busy, onClick = {
                    load { if (draft.id == null) api.createMember(draft) else api.updateMember(draft) }
                }) { Text("Salvar") }
            },
            dismissButton = { TextButton(enabled = !busy, onClick = { editing = null }) { Text("Cancelar") } })
    }
}
