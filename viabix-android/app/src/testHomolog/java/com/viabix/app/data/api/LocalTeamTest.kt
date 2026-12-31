package com.viabix.app.data.api

import kotlinx.coroutines.runBlocking
import org.junit.Assert.*
import org.junit.Test

class LocalTeamTest {
    private var disk: String? = null
    private fun open() = LocalApi({ disk }, { disk = it })
    private val api = open()
    private val reader = TeamEdit("Ana", "ana@example.test", "visitante", "Teste-1234")

    @Test fun quotaAndReactivation() = runBlocking {
        assertTrue(api.createMember(reader).isSuccessful)
        assertFalse(api.createMember(reader.copy(email = reader.email.uppercase())).isSuccessful)
        assertTrue(api.createMember(reader.copy(email = "b@example.test")).isSuccessful)
        val team = api.team().body()!!
        assertEquals(3, team.quota.used)
        assertFalse(team.quota.allowed)
        val extra = reader.copy(email = "c@example.test")
        assertFalse(api.createMember(extra).isSuccessful)
        val id = team.usuarios.first { it.email == reader.email }.id
        assertTrue(api.changeStatus(TeamStatus(id, 0)).isSuccessful)
        assertFalse(api.login(reader.email, reader.senha).isSuccessful)
        assertTrue(api.createMember(extra).isSuccessful)
        assertFalse(api.changeStatus(TeamStatus(id, 1)).isSuccessful)
        assertFalse(disk!!.contains(reader.senha))
    }

    @Test fun loginAndPermissionsAfterRestart() = runBlocking {
        assertTrue(api.createMember(reader).isSuccessful)
        val id = api.team().body()!!.usuarios.last().id
        assertFalse(api.login(reader.email, "outra").isSuccessful)
        assertEquals("visitante", api.login(reader.email.uppercase(), reader.senha).body()!!.user!!.nivel)
        assertTrue(open().getProject(1).isSuccessful)
        assertEquals(403, open().saveProject("{}").code())
        assertEquals(403, api.deleteProject(1).code())
        assertEquals(403, api.team().code())
        assertEquals(403, api.changeStatus(TeamStatus(id, 0)).code())
        assertTrue(api.login("demo", "local").isSuccessful)
        assertTrue(api.updateMember(reader.copy(id = id, nivel = "usuario", senha = "")).isSuccessful)
        assertEquals("usuario", api.login(reader.email, reader.senha).body()!!.user!!.nivel)
        assertEquals(403, api.deleteProject(1).code())
        assertEquals(403, api.team().code())
    }
}
