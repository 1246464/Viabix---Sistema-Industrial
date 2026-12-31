package com.viabix.app.data.api

import com.google.gson.JsonObject
import com.viabix.app.presentation.screens.viabilidade.*
import java.math.RoundingMode

private fun JsonObject.number(key: String) = str(key).toDoubleOrNull()?.takeIf { it.isFinite() }
private fun Double.money() = toBigDecimal().setScale(2, RoundingMode.HALF_UP).toDouble()
private fun ratio(a: Double?, b: Double?, factor: Double = 1.0) =
    if (a != null && b != null && b > 0) a * factor / b else null

private fun metric(name: String, unit: String, plan: Double?, actual: Double?, count: Int? = null): Medida {
    val delta = if (plan != null && actual != null) actual - plan else null
    return Medida(name, unit, plan, actual?.money(), delta?.money(), ratio(delta, plan, 100.0)?.money(), count)
}

// Mesma cobertura por indicador de api/lib/projeto_metricas.php. Um campo vazio não vale zero.
private class Totals(anvi: JsonObject) {
    private val plan = anvi.obj("financeiro")
    private val costs = plan?.obj("custos")
    private val sales = plan?.obj("receitas")
    private val volume = anvi.number("volumeMensal")
    private val cost = costs?.number("custo_total_mensal") ?: costs?.number("custo_unitario")?.let { volume?.times(it) }
    private val revenue = sales?.number("receita_mensal") ?: sales?.number("preco_sugerido")?.let { volume?.times(it) }
    private val profit = sales?.number("lucro_liquido_mensal")
    private val investment = plan?.obj("investimentos")?.number("investimento_total")
    private val sums = mutableMapOf<String, Double>()
    private val counts = mutableMapOf<String, Int>()
    private var balance: Double? = null
    var balanceMonth: String? = null
        private set

    fun append(month: String, data: JsonObject, cumulative: Boolean): Map<String, Medida> {
        val result = linkedMapOf<String, Medida>()
        fun count(key: String) = if (cumulative) counts[key] ?: 0 else null
        fun add(key: String, amount: Double) { sums[key] = (sums[key] ?: 0.0) + amount }
        fun flow(key: String, field: String, label: String, unit: String, expected: Double?) {
            data.number(field)?.let {
                add(key, it)
                counts[key] = (counts[key] ?: 0) + 1
            }
            val target = if (cumulative) counts[key]?.let { expected?.times(it)?.money() } else expected
            result[key] = metric(label, unit, target, sums[key], count(key))
        }
        flow("custo", "custo_real", "Custo", "R$", cost)
        flow("volume", "volume_real", "Produção", "peças", volume)
        flow("receita", "receita_real", "Receita", "R$", revenue)
        flow("lucro", "lucro_liquido_real", "Lucro líquido", "R$", profit)
        fun pair(key: String, a: String, b: String, label: String, unit: String, expected: Double?, factor: Double) {
            val x = data.number(a)
            val y = data.number(b)
            if (x != null && y != null) {
                add(key + "A", x)
                add(key + "B", y)
                counts[key] = (counts[key] ?: 0) + 1
            }
            result[key] = metric(label, unit, expected, ratio(sums[key + "A"], sums[key + "B"], factor), count(key))
        }
        pair("unitario", "custo_real", "volume_real", "Custo por peça", "R$",
            ratio(cost, volume) ?: costs?.number("custo_unitario"), 1.0)
        pair("margem", "lucro_liquido_real", "receita_real", "Margem líquida", "%", ratio(profit, revenue, 100.0)?.money(), 100.0)
        data.number("investimento_real")?.let { balance = it; balanceMonth = month }
        result["investimento"] = metric("Investimento acumulado", "R$", investment, balance)
        val mean = ratio(sums["lucro"], counts["lucro"]?.toDouble())
        result["roi"] = metric("ROI anualizado", "%", ratio(profit, investment, 1200.0)?.money(), ratio(mean, balance, 1200.0), count("lucro"))
        result["payback"] = metric("Retorno projetado", "meses", ratio(investment?.takeIf { it > 0 }, profit)?.money(),
            ratio(balance?.takeIf { it > 0 }, mean), count("lucro"))
        return result
    }
}

internal fun localReport(anvi: JsonObject, project: JsonObject?): DashboardViabilidadeResponse {
    val totals = Totals(anvi)
    var gaps = 0
    var partial = 0
    var previous: Int? = null
    val months = project?.obj("historicoMensal")?.entrySet().orEmpty().sortedBy { it.key }
        .mapIndexed { index, (month, entry) ->
            val position = month.take(4).toInt() * 12 + month.takeLast(2).toInt()
            previous?.let { gaps += position - it - 1 }
            previous = position
            val monthly = Totals(anvi).append(month, entry.asJsonObject, false)
            if (listOf("custo", "volume", "receita", "lucro").any { monthly[it]?.realizado == null }) partial++
            val accumulated = totals.append(month, entry.asJsonObject, true)
            MesProjeto(month, monthly, Acumulado(month, index + 1, accumulated, totals.balanceMonth))
        }
    val last = months.lastOrNull()
    val missing = when {
        project == null -> listOf("Vincule um projeto a esta revisão.")
        last == null -> listOf("Registre uma medição mensal no projeto.")
        else -> emptyList()
    }
    return DashboardViabilidadeResponse(
        anvi = AnviData(anvi.str("id"), anvi.str("numero"), anvi.str("revisao"), anvi.str("cliente"),
            anvi.str("projeto"), anvi.str("produto"), anvi.str("status"), anvi.str("dataANVI"), ""),
        analise = null, viabilidade = null, compatibilidades = emptyList(),
        decisao = Decisao(missing, emptyList()),
        comparacao = Comparacao(last?.competencia, last?.indicadores ?: Totals(anvi).append("", JsonObject(), false),
            Historico(months, last?.acumulado, gaps, partial))
    )
}
