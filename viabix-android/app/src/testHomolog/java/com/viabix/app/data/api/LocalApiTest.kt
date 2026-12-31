package com.viabix.app.data.api

import com.viabix.app.BuildConfig
import com.viabix.app.presentation.screens.anvis.AnviFormUiState
import com.viabix.app.presentation.screens.anvis.buildAnviPayload
import com.viabix.app.presentation.screens.projects.ProjectFormUiState
import com.viabix.app.presentation.screens.projects.buildProjectPayload
import com.viabix.app.presentation.screens.projects.readMonthlyHistory
import kotlinx.coroutines.runBlocking
import org.junit.Assert.*
import org.junit.Test

class LocalApiTest {
    private var disk: String? = null
    private fun open() = LocalApi({ disk }, { disk = it })
    private val api = open()
    private val state = ProjectFormUiState(id = 1, projectName = "Teste", cliente = "Demo",
        leaderId = "1", anviNumber = "HML-001", revision = "00")
    private suspend fun project() = api.getProject(1).body()!!.data!!
    private suspend fun history() = open().getDashboardViabilidade("HML-001_00").body()!!.comparacao!!.historico!!

    @Test fun offlineAccountAndBilling() = runBlocking {
        assertTrue(BuildConfig.HOMOLOGACAO)
        assertEquals("", BuildConfig.API_BASE_URL)
        assertTrue(api.login("demo", "local").body()!!.success)
        assertEquals(401, api.login("outro", "teste").code())
        assertNull(api.getInvoices().body()!!.invoices.single().billingUrl)
        assertTrue(api.getSubscription().body()!!.subscription!!.plan!!.features.projects)
        assertEquals(2, api.getProjectLeaders().body()!!.data.size)
        assertEquals(1, api.getDashboardStats().body()!!.vinculos)
        assertEquals(0, api.getProjects().body()!!.data.single().progressPercent)
    }

    @Test fun initialSampleMatchesMonthlyAndCumulativeIndicators() = runBlocking {
        val report = api.getDashboardViabilidade("HML-001").body()!!
        assertNull(report.viabilidade)
        val history = report.comparacao!!.historico!!
        assertEquals(listOf("2025-12", "2026-01"), history.mensal.map { it.competencia })
        assertEquals(30.0, history.mensal.first().indicadores["custo"]!!.desvio_pct)
        assertEquals(-10.0, history.mensal.last().indicadores["custo"]!!.desvio_pct)
        val totals = history.acumulado!!.indicadores
        assertEquals(2000.0, totals["custo"]!!.previsto)
        assertEquals(2200.0, totals["custo"]!!.realizado)
        assertEquals(10.0, totals["custo"]!!.desvio_pct)
        assertEquals(110.0, totals["unitario"]!!.realizado)
        assertEquals(10.0, totals["margem"]!!.realizado)
        assertEquals(2500.0, totals["investimento"]!!.realizado)
        assertEquals(96.0, totals["roi"]!!.realizado)
        assertEquals(12.5, totals["payback"]!!.realizado)
        assertEquals(6.67, totals["payback"]!!.previsto)
        assertEquals(20.0, totals["volume"]!!.realizado)
        assertEquals(4000.0, totals["receita"]!!.realizado)
        assertEquals(400.0, totals["lucro"]!!.realizado)
    }

    @Test fun newMonthPersistsAndKeepsZeroSeparateFromMissing() = runBlocking {
        val form = state.copy(measurements = mapOf("competencia" to "2026-03", "custo_real" to "0"))
        val payload = buildProjectPayload(project(), form)
        assertTrue(api.saveProject(payload.toString()).isSuccessful)
        assertEquals(409, api.saveProject(payload.toString()).code())
        val h = history()
        assertEquals(3, h.mensal.size)
        assertEquals(1, h.meses_sem_lancamento)
        assertEquals(1, h.meses_incompletos)
        assertEquals(0.0, h.mensal.last().indicadores["custo"]!!.realizado)
        assertNull(h.mensal.last().indicadores["volume"]!!.realizado)
        assertEquals(3000.0, h.acumulado!!.indicadores["custo"]!!.previsto)
        assertEquals(20.0, h.acumulado!!.indicadores["volume"]!!.previsto)
        assertEquals("2026-01", h.acumulado!!.investimento_em)
    }

    @Test fun correctionToDecemberKeepsJanuary() = runBlocking {
        val source = project()
        val values = readMonthlyHistory(source).getValue("2025-12") + ("custo_real" to "1.050,50")
        val body = buildProjectPayload(source, state.copy(measurements = values, selectedMonth = "2025-12"))
        assertTrue(api.saveProject(body.toString()).isSuccessful)
        assertEquals("2026-01", project().obj("realizado")!!.str("competencia"))
        assertEquals(2, readMonthlyHistory(project()).size)
        assertEquals(1950.5, history().acumulado!!.indicadores["custo"]!!.realizado)
    }

    @Test fun changesToPlanReachReportAndStaleCopiesFail() = runBlocking {
        val source = api.getAnvi("HML-001_00").body()!!
        val form = AnviFormUiState(id = source.str("id"), numero = "HML-001", revisao = "00",
            volumeMensal = "10", custoTotalMensal = "1250,00")
        val body = buildAnviPayload(source, form)
        assertEquals(2, api.saveAnvi(body).body()!!.versao)
        assertEquals(409, api.saveAnvi(body).code())
        assertEquals(2500.0, history().acumulado!!.indicadores["custo"]!!.previsto)
        assertEquals(2200.0, history().acumulado!!.indicadores["custo"]!!.realizado)
    }

    @Test fun revisionsStaySeparateAndLinkedRecordsAreProtected() = runBlocking {
        val original = api.getAnvi("HML-001_00").body()!!
        val revision = buildAnviPayload(original, AnviFormUiState(id = original.str("id"),
            numero = "HML-001", revisao = "01"))
        assertTrue(api.saveAnvi(revision).isSuccessful)
        assertEquals(2, api.getAnvis(limit = 1).body()!!.totalPages)
        assertEquals(409, api.getDashboardViabilidade("HML-001").code())
        assertEquals(2, history().mensal.size)
        val id = revision.str("id")
        assertNull(api.getDashboardViabilidade(id).body()!!.comparacao!!.historico!!.acumulado)
        val newProject = buildProjectPayload(null, state.copy(id = null, revision = "01"))
        val key = api.saveProject(newProject.toString()).body()!!.insertId!!
        assertEquals(409, api.saveProject(newProject.toString()).code())
        assertEquals(409, api.deleteAnvi(DeleteAnviRequest(id)).code())
        assertTrue(api.deleteProject(key).isSuccessful)
        assertTrue(api.deleteAnvi(DeleteAnviRequest(id)).isSuccessful)
        assertEquals(404, api.getAnvi(id).code())
        assertEquals(1, api.getProjects().body()!!.total)
    }
}
