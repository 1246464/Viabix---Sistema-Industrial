package com.viabix.app.presentation.screens.viabilidade

data class ViabilidadeUiState(
    val isLoading: Boolean = false,
    val anviId: String = "",
    val anviData: AnviData? = null,
    val analiseData: AnaliseData? = null,
    val viabilidadeData: ViabilidadeData? = null,
    val comparacao: Comparacao? = null,
    val decisao: Decisao? = null,
    val compatibilidades: List<Compatibilidade> = emptyList(),
    val error: String? = null
)

data class AnviData(
    val id: String,
    val numero: String,
    val revisao: String,
    val cliente: String,
    val projeto: String,
    val produto: String,
    val status: String,
    val data_anvi: String,
    val data_criacao: String
)

data class AnaliseData(
    val financeiro: FinanceiroAnalise,
    val planejamento: PlanejamentoAnalise,
    val qualidade: QualidadeAnalise,
    val recursos: RecursosAnalise
)

data class Comparacao(
    val competencia: String?,
    val indicadores: Map<String, Medida>,
    val historico: Historico? = null,
    val sem_competencia: Boolean = false
)
data class Historico(val mensal: List<MesProjeto>, val acumulado: Acumulado?, val meses_sem_lancamento: Int, val meses_incompletos: Int = 0)
data class MesProjeto(val competencia: String, val indicadores: Map<String, Medida>, val acumulado: Acumulado)
data class Acumulado(val ate: String, val meses: Int, val indicadores: Map<String, Medida>, val investimento_em: String?)
data class Medida(
    val indicador: String, val unidade: String, val previsto: Double?, val realizado: Double?,
    val diferenca: Double?, val desvio_pct: Double? = null, val meses_medidos: Int? = null
)

data class FinanceiroAnalise(
    val investimento: Double,
    val roi_esperado: Double,
    val payback_meses: Double,
    val desvio_estimado_realizado_pct: Double?,
    val score: Double?
)

data class PlanejamentoAnalise(
    val progresso_projeto: Double?,
    val pontualidade_pct: Double?,
    val score: Double?
)

data class QualidadeAnalise(
    val apqp_nao: Int,
    val cpk_abaixo: Int,
    val score: Double?
)

data class RecursosAnalise(
    val previstos: List<String>?,
    val utilizados: List<String>?,
    val score: Double?
)

data class ViabilidadeData(
    val score_geral: Double,
    val status: String,
    val recomendacao: String
)

data class Compatibilidade(
    val area: String,
    val status: String,
    val score: Double?,
    val detalhes: String
)

data class Decisao(val dados_incompletos: List<String>?, val prioridades: List<Prioridade>?)
data class Prioridade(val titulo: String, val prioridade: String, val acao: String)
