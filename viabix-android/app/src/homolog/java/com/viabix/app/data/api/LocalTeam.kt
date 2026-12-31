package com.viabix.app.data.api

import com.google.gson.JsonObject
import java.security.MessageDigest
import java.util.UUID
import javax.crypto.SecretKeyFactory
import javax.crypto.spec.PBEKeySpec

internal const val LOCAL_LIMIT = 3
private val demo = TeamMember("1", "Administrador de teste", null, "admin", 1, true)

private fun JsonObject.people() = obj("team") ?: JsonObject().also { add("team", it) }
private fun JsonObject.member() = TeamMember(str("id"), str("nome"), str("email"), str("nivel"), get("ativo").asInt, false)
internal fun JsonObject.teamInfo(): TeamResponse {
    val members = listOf(demo) + people().records().map { it.member().copy(protegido = it.str("id") == str("session")) }
    val used = members.count { it.ativo == 1 }
    return TeamResponse("Empresa fictícia", TeamQuota("Starter", used, LOCAL_LIMIT, used < LOCAL_LIMIT), members)
}

internal fun JsonObject.activeMember(): TeamMember? {
    val id = str("session").ifBlank { demo.id }
    return teamInfo().usuarios.singleOrNull { it.id == id && it.ativo == 1 }
}

// Homologação offline. A versão online autentica exclusivamente na API.
private fun derive(password: String, salt: String): String {
    val spec = PBEKeySpec(password.toCharArray(), salt.toByteArray(), 180000, 256)
    return try {
        SecretKeyFactory.getInstance("PBKDF2WithHmacSHA1").generateSecret(spec).encoded.joinToString("") {
            (it.toInt() and 255).toString(16).padStart(2, '0')
        }
    } finally {
        spec.clearPassword()
    }
}

internal fun JsonObject.authenticate(login: String, password: String): TeamMember? {
    if (login == "demo" && password == "local") return demo
    val row = people().records().singleOrNull { it.str("email").equals(login.trim(), true) && it.str("ativo") == "1" }
        ?: return null
    return row.member().takeIf {
        MessageDigest.isEqual(row.str("digest").toByteArray(), derive(password, row.str("salt")).toByteArray())
    }
}

internal fun JsonObject.editMember(data: TeamEdit): String? {
    val rows = people()
    val email = data.email.trim().lowercase()
    if (data.id == null && !teamInfo().quota.allowed) return "O plano atingiu o limite de usuários."
    if (data.nome.isBlank() || !email.matches(Regex("[^@\\s]+@[^@\\s]+\\.[^@\\s]+")) ||
        data.nivel !in listOf("admin", "usuario", "visitante")) return "Confira nome, e-mail e perfil."
    if (rows.records().any { it.str("email") == email && it.str("id") != data.id }) return "E-mail já cadastrado."
    val id = data.id ?: UUID.randomUUID().toString()
    if (activeMember()?.id == id) return "Não altere seu próprio acesso."
    val row = if (data.id == null) JsonObject().apply { addProperty("ativo", 1) }
        else rows.obj(id) ?: return "Usuário indisponível."
    if (data.id == null || data.senha.isNotEmpty()) {
        if (data.senha.toByteArray().size !in 8..72) return "Use uma senha de teste de 8 a 72 bytes."
        val salt = UUID.randomUUID().toString()
        row.addProperty("salt", salt)
        row.addProperty("digest", derive(data.senha, salt))
    }
    row.addProperty("id", id)
    row.addProperty("nome", data.nome.trim())
    row.addProperty("email", email)
    row.addProperty("nivel", data.nivel)
    rows.add(id, row)
    return null
}

internal fun JsonObject.setActive(status: TeamStatus): String? {
    if (activeMember()?.id == status.id || status.ativo !in 0..1) return "Ação indisponível."
    val row = people().obj(status.id) ?: return "Usuário indisponível."
    if (status.ativo == 1 && row.str("ativo") == "0" && !teamInfo().quota.allowed) return "Limite atingido."
    row.addProperty("ativo", status.ativo)
    return null
}
