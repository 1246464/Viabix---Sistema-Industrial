package com.viabix.app.presentation.forms

import com.google.gson.Gson
import com.viabix.app.data.api.AnviSummary
import com.viabix.app.data.api.ProjectSummary
import com.viabix.app.presentation.buscaPendente
import com.viabix.app.presentation.screens.anvis.AnviListUiState
import com.viabix.app.presentation.screens.anvis.filtrar
import com.viabix.app.presentation.screens.projects.ProjectFormUiState
import com.viabix.app.presentation.screens.projects.ProjectsUiState
import com.viabix.app.presentation.screens.projects.filtrar
import com.viabix.app.presentation.screens.projects.medicaoAlterada
import com.viabix.app.presentation.screens.viabilidade.DashboardViabilidadeResponse
import org.junit.Assert.*
import org.junit.Test

class FluxoAplicativosTest {
    @Test fun pesquisaIncluiResultadosDepoisDaPrimeiraPagina() {
        for (n in listOf(31, 101)) {
            val termo = "cliente $n"
            var pagina = 1
            while (buscaPendente(termo, pagina, 4)) pagina++
            assertEquals(4, pagina)
            assertFalse(buscaPendente("", 1, 4))
            val clientes = (1..101).take(pagina * 30)
            val anvis = AnviListUiState(items = clientes.map { AnviSummary(id = "$it", cliente = "Cliente $it") })
            val projetos = ProjectsUiState(items = clientes.map { ProjectSummary(id = it, cliente = "Cliente $it") })
            assertEquals("$n", anvis.filtrar(termo).single().id)
            assertEquals(n, projetos.filtrar(termo).single().id)
        }
    }

    @Test fun rascunhoEZeroExigemConfirmacaoAntesDaTroca() {
        val antigo = mapOf("custo_real" to "90")
        val projeto = ProjectFormUiState(selectedMonth = "2026-01", history = mapOf("2026-01" to antigo), measurements = antigo)
        assertFalse(projeto.medicaoAlterada())
        assertTrue(projeto.copy(measurements = mapOf("custo_real" to "0")).medicaoAlterada())
        assertTrue(projeto.copy(selectedMonth = null).medicaoAlterada())
    }

    @Test fun diagnosticoLePrioridadesEMesesParciais() {
        val resultado = Gson().fromJson("""{
            "decisao":{"prioridades":[{"titulo":"Custo alto","prioridade":"Alta","acao":"Conferir custo"}],
            "dados_incompletos":["volume"]},
            "comparacao":{"indicadores":{},"sem_competencia":true,
            "historico":{"mensal":[],"meses_incompletos":2}}
        }""", DashboardViabilidadeResponse::class.java)
        assertEquals("Custo alto", resultado.decisao?.prioridades?.single()?.titulo)
        assertEquals("volume", resultado.decisao?.dados_incompletos?.single())
        assertEquals(2, resultado.comparacao?.historico?.meses_incompletos)
        assertEquals(true, resultado.comparacao?.sem_competencia)
    }
}
