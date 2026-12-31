package com.viabix.app.presentation.screens.viabilidade

import com.viabix.app.BuildConfig
import androidx.compose.foundation.background
import androidx.compose.foundation.layout.*
import androidx.compose.foundation.lazy.LazyColumn
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.material3.*
import androidx.compose.runtime.*
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.text.font.FontWeight
import androidx.compose.ui.unit.dp
import androidx.compose.ui.unit.sp
import androidx.hilt.navigation.compose.hiltViewModel

@Composable
fun ViabilidadeDashboardScreen(
    viewModel: ViabilidadeViewModel = hiltViewModel(),
    initialAnviId: String = "",
    onNavigateBack: () -> Unit
) {
    val uiState by viewModel.uiState.collectAsState()
    val selection = initialAnviId.ifBlank { if (BuildConfig.HOMOLOGACAO) "HML-001" else "" }
    var anviInput by remember(initialAnviId) { mutableStateOf(selection) }

    LaunchedEffect(initialAnviId) {
        if (selection.isNotBlank()) {
            viewModel.loadViabilidadeData(selection)
        }
    }

    Column(
        modifier = Modifier
            .fillMaxSize()
            .background(Color(0xFFF8F8F8))
    ) {
        // Header
        Surface(
            modifier = Modifier
                .fillMaxWidth()
                .height(80.dp),
            color = Color(0xFF165a38)
        ) {
            Row(
                modifier = Modifier
                    .fillMaxSize()
                    .padding(16.dp),
                verticalAlignment = Alignment.CenterVertically,
                horizontalArrangement = Arrangement.SpaceBetween
            ) {
                Text(
                    "Dashboard de Viabilidade",
                    fontSize = 20.sp,
                    fontWeight = FontWeight.Bold,
                    color = Color.White
                )
                Button(
                    onClick = onNavigateBack,
                    colors = ButtonDefaults.buttonColors(
                        containerColor = Color.White
                    )
                ) {
                    Text("Voltar", color = Color(0xFF165a38))
                }
            }
        }

        LazyColumn(
            modifier = Modifier
                .fillMaxSize()
                .padding(16.dp),
            verticalArrangement = Arrangement.spacedBy(12.dp)
        ) {
            // Input Section
            item {
                Card(
                    modifier = Modifier.fillMaxWidth(),
                    shape = RoundedCornerShape(12.dp),
                    colors = CardDefaults.cardColors(containerColor = Color.White)
                ) {
                    Column(
                        modifier = Modifier.padding(16.dp),
                        verticalArrangement = Arrangement.spacedBy(12.dp)
                    ) {
                        TextField(
                            value = anviInput,
                            onValueChange = { anviInput = it },
                            label = { Text(if (BuildConfig.HOMOLOGACAO) "Número ou ID da ANVI" else "ID da ANVI") },
                            modifier = Modifier.fillMaxWidth(),
                            singleLine = true,
                            colors = TextFieldDefaults.colors(
                                focusedContainerColor = Color(0xFFF5F5F5),
                                unfocusedContainerColor = Color(0xFFF5F5F5),
                                focusedIndicatorColor = Color(0xFF1d7a4a)
                            )
                        )
                        Button(
                            onClick = {
                                if (anviInput.isNotBlank()) {
                                    viewModel.loadViabilidadeData(anviInput)
                                }
                            },
                            modifier = Modifier
                                .fillMaxWidth()
                                .height(48.dp),
                            colors = ButtonDefaults.buttonColors(
                                containerColor = Color(0xFF1d7a4a)
                            )
                        ) {
                            Text("Carregar Análise", color = Color.White, fontSize = 16.sp)
                        }
                    }
                }
            }

            // Loading state
            if (uiState.isLoading) {
                item {
                    Box(
                        modifier = Modifier
                            .fillMaxWidth()
                            .height(200.dp),
                        contentAlignment = Alignment.Center
                    ) {
                        CircularProgressIndicator(color = Color.White)
                    }
                }
            }

            // Error state
            if (uiState.error != null) {
                item {
                    Card(
                        modifier = Modifier.fillMaxWidth(),
                        shape = RoundedCornerShape(12.dp),
                        colors = CardDefaults.cardColors(containerColor = Color(0xFFffebee))
                    ) {
                        Column(
                            modifier = Modifier.padding(16.dp)
                        ) {
                            Text(
                                "❌ Erro ao carregar",
                                fontSize = 16.sp,
                                fontWeight = FontWeight.Bold,
                                color = Color(0xFFC62828)
                            )
                            Text(
                                uiState.error ?: "Erro desconhecido",
                                color = Color(0xFFC62828),
                                modifier = Modifier.padding(top = 8.dp)
                            )
                        }
                    }
                }
            }

            // ANVI Info
            if (uiState.anviData != null && !uiState.isLoading && uiState.error == null) {
                item {
                    Card(
                        modifier = Modifier.fillMaxWidth(),
                        shape = RoundedCornerShape(12.dp),
                        colors = CardDefaults.cardColors(containerColor = Color.White)
                    ) {
                        Column(
                            modifier = Modifier.padding(16.dp),
                            verticalArrangement = Arrangement.spacedBy(12.dp)
                        ) {
                            Text(
                                "📋 Informações do ANVI",
                                fontSize = 16.sp,
                                fontWeight = FontWeight.Bold,
                                color = Color(0xFF27ae60)
                            )
                            InfoRow("ID:", uiState.anviData!!.id)
                            InfoRow("Número:", uiState.anviData!!.numero)
                            InfoRow("Cliente:", uiState.anviData!!.cliente)
                            InfoRow("Projeto:", uiState.anviData!!.projeto)
                            InfoRow("Status:", uiState.anviData!!.status)
                        }
                    }
                }
            }

            // Viability Score
            if (uiState.viabilidadeData != null && !uiState.isLoading && uiState.error == null) {
                item {
                    Card(
                        modifier = Modifier.fillMaxWidth(),
                        shape = RoundedCornerShape(12.dp),
                        colors = CardDefaults.cardColors(containerColor = Color.White)
                    ) {
                        Column(
                            modifier = Modifier.padding(16.dp),
                            horizontalAlignment = Alignment.CenterHorizontally,
                            verticalArrangement = Arrangement.spacedBy(12.dp)
                        ) {
                            Text(
                                "Viabilidade geral",
                                fontSize = 16.sp,
                                fontWeight = FontWeight.Bold,
                                color = Color(0xFF27ae60)
                            )
                            
                            // Score Circle
                            Box(
                                modifier = Modifier
                                    .size(100.dp)
                                    .background(
                                        color = Color(0xFF346275),
                                        shape = RoundedCornerShape(50.dp)
                                    ),
                                contentAlignment = Alignment.Center
                            ) {
                                Text(
                                    "${uiState.viabilidadeData!!.score_geral}",
                                    fontSize = 36.sp,
                                    fontWeight = FontWeight.Bold,
                                    color = Color.White
                                )
                            }

                            Text(
                                uiState.viabilidadeData!!.status,
                                fontSize = 20.sp,
                                fontWeight = FontWeight.Bold,
                                color = Color(0xFF346275)
                            )
                            Text(
                                uiState.viabilidadeData!!.recomendacao,
                                fontSize = 14.sp,
                                color = Color.Gray
                            )
                        }
                    }
                }
            }

            if (!uiState.isLoading && uiState.error == null) {
                val avisos = buildList {
                    if (BuildConfig.HOMOLOGACAO && uiState.anviData != null) add("Simulação local do previsto e realizado. A nota de viabilidade e a análise detalhada dependem do servidor.")
                    val c = uiState.comparacao
                    if (c?.sem_competencia == true) add("Atribua um mês à medição sem data para incluí-la no acumulado.")
                    c?.historico?.meses_incompletos?.takeIf { it > 0 }?.let { add("Meses com dados parciais · $it") }
                    uiState.decisao?.prioridades.orEmpty().forEach { add("${it.prioridade} · ${it.titulo}. ${it.acao}") }
                    uiState.decisao?.dados_incompletos?.takeIf { it.isNotEmpty() }?.let {
                        add("Dados pendentes · " + it.joinToString(", "))
                    }
                }
                if (avisos.isNotEmpty()) item { AnalysisCard("Prioridades e pendências", null, avisos) }
                uiState.comparacao?.let { c ->
                    item {
                        AnalysisCard("Última medição · " + (c.competencia ?: "Sem mês"), null,
                            c.indicadores.values.map { it.descricao() })
                    }
                    c.historico?.acumulado?.let { total ->
                        item {
                            AnalysisCard("Acumulado até " + total.ate, null, listOf(
                                "Meses registrados " + total.meses + " · Lacunas " + c.historico.meses_sem_lancamento,
                                "Último saldo de investimento " + (total.investimento_em ?: "—")
                            ) + total.indicadores.values.map { it.descricao(total.meses) })
                        }
                        c.historico.mensal.asReversed().forEach { month ->
                            item {
                                var expanded by remember(month.competencia) { mutableStateOf(false) }
                                OutlinedButton(onClick = { expanded = !expanded }) {
                                    Text(month.competencia + if (expanded) " · Ocultar" else " · Ver mês e acumulado")
                                }
                                if (expanded) {
                                    AnalysisCard("ANVI → Realizado", null, month.indicadores.values.map { it.descricao() })
                                    AnalysisCard("Até " + month.competencia, null,
                                        month.acumulado.indicadores.values.map { it.descricao(month.acumulado.meses) })
                                }
                            }
                        }
                    }
                }
            }

            // Detailed Analysis
            if (uiState.analiseData != null && !uiState.isLoading && uiState.error == null) {
                item {
                    Text(
                        "🔬 Análise Detalhada",
                        fontSize = 16.sp,
                        fontWeight = FontWeight.Bold,
                        color = Color.White,
                        modifier = Modifier.padding(top = 12.dp)
                    )
                }

                // Financial
                item {
                    AnalysisCard(
                        title = "Financeiro",
                        score = uiState.analiseData!!.financeiro.score,
                        details = listOf(
                            "Investimento: R$ ${uiState.analiseData!!.financeiro.investimento.toLocaleString()}",
                            "ROI: ${uiState.analiseData!!.financeiro.roi_esperado}%",
                            "Payback " + (uiState.analiseData!!.financeiro.payback_meses.takeIf { it > 0 }?.let { "$it meses" } ?: "indisponível"),
                            "Desvio mensal " + (uiState.analiseData!!.financeiro.desvio_estimado_realizado_pct?.let { "$it%" } ?: "sem dados")
                        )
                    )
                }

                // Planning
                item {
                    AnalysisCard(
                        title = "Planejamento",
                        score = uiState.analiseData!!.planejamento.score,
                        details = listOf(
                            "Avanço ponderado " + (uiState.analiseData!!.planejamento.progresso_projeto?.let { "$it%" } ?: "sem dados"),
                            "Pontualidade " + (uiState.analiseData!!.planejamento.pontualidade_pct?.let { "$it%" } ?: "sem dados")
                        )
                    )
                }

                // Quality
                item {
                    AnalysisCard(
                        title = "Qualidade",
                        score = uiState.analiseData!!.qualidade.score,
                        details = listOf(
                            "Respostas negativas no APQP " + uiState.analiseData!!.qualidade.apqp_nao,
                            "Cpk abaixo da meta " + uiState.analiseData!!.qualidade.cpk_abaixo
                        )
                    )
                }

                // Resources
                item {
                    AnalysisCard(
                        title = "Recursos",
                        score = uiState.analiseData!!.recursos.score,
                        details = listOf(
                            "Previstos " + uiState.analiseData!!.recursos.previstos.orEmpty().joinToString(),
                            "Utilizados " + uiState.analiseData!!.recursos.utilizados.orEmpty().joinToString()
                        )
                    )
                }
            }

            // Compatibilities
            if (uiState.compatibilidades.isNotEmpty() && !uiState.isLoading && uiState.error == null) {
                item {
                    Text(
                        "✅ Compatibilidades por Área",
                        fontSize = 16.sp,
                        fontWeight = FontWeight.Bold,
                        color = Color.White,
                        modifier = Modifier.padding(top = 12.dp)
                    )
                }

                items(uiState.compatibilidades.size) { index ->
                    val comp = uiState.compatibilidades[index]
                    CompatibilityCard(comp)
                }
            }

            // Bottom spacing
            item {
                Spacer(modifier = Modifier.height(20.dp))
            }
        }
    }
}

@Composable
fun InfoRow(label: String, value: String) {
    Row(
        modifier = Modifier.fillMaxWidth(),
        horizontalArrangement = Arrangement.SpaceBetween
    ) {
        Text(label, fontWeight = FontWeight.Bold, color = Color.Black)
        Text(value, color = Color.Gray)
    }
}

private fun Medida.descricao(months: Int? = null): String {
    val numbers = java.text.NumberFormat.getNumberInstance(java.util.Locale("pt", "BR"))
    fun show(value: Double?) = value?.let { numbers.format(it) } ?: "—"
    val change = if (unidade == "%") " p.p." else desvio_pct?.let { " (" + show(it) + "%)" }.orEmpty()
    val count = if (months != null && meses_medidos != null) " · $meses_medidos/$months meses" else ""
    return "$indicador $unidade   " + show(previsto) + " → " + show(realizado) + "   Δ " + show(diferenca) + change + count
}

@Composable
fun AnalysisCard(title: String, score: Double?, details: List<String>) {
    Card(
        modifier = Modifier.fillMaxWidth(),
        shape = RoundedCornerShape(12.dp),
        colors = CardDefaults.cardColors(containerColor = Color.White)
    ) {
        Row(
            modifier = Modifier.padding(16.dp),
            horizontalArrangement = Arrangement.spacedBy(16.dp),
            verticalAlignment = Alignment.CenterVertically
        ) {
            if (score != null) Box(
                modifier = Modifier
                    .size(70.dp)
                    .background(
                        color = Color(0xFF346275),
                        shape = RoundedCornerShape(35.dp)
                    ),
                contentAlignment = Alignment.Center
            ) {
                Text(
                    score?.toString() ?: "—",
                    fontSize = 24.sp,
                    fontWeight = FontWeight.Bold,
                    color = Color.White
                )
            }

            // Details
            Column(
                verticalArrangement = Arrangement.spacedBy(8.dp)
            ) {
                Text(
                    title,
                    fontSize = 14.sp,
                    fontWeight = FontWeight.Bold,
                    color = Color.Black
                )
                details.forEach { detail ->
                    Text(detail, fontSize = 12.sp, color = Color.Gray)
                }
            }
        }
    }
}

@Composable
fun CompatibilityCard(compatibility: Compatibilidade) {
    Card(
        modifier = Modifier.fillMaxWidth(),
        shape = RoundedCornerShape(12.dp),
        colors = CardDefaults.cardColors(containerColor = Color.White)
    ) {
        Row(
            modifier = Modifier.padding(16.dp),
            horizontalArrangement = Arrangement.spacedBy(12.dp),
            verticalAlignment = Alignment.CenterVertically
        ) {
            // Icon
            Box(
                modifier = Modifier
                    .size(50.dp)
                    .background(
                        color = if (compatibility.status == "compativel") Color(0xFF4CAF50) else Color(0xFFf44336),
                        shape = RoundedCornerShape(25.dp)
                    ),
                contentAlignment = Alignment.Center
            ) {
                Text(
                    if (compatibility.status == "sem_dados") "—" else if (compatibility.status == "compativel") "✓" else "✗",
                    fontSize = 24.sp,
                    color = Color.White,
                    fontWeight = FontWeight.Bold
                )
            }

            // Details
            Column(
                modifier = Modifier.weight(1f),
                verticalArrangement = Arrangement.spacedBy(4.dp)
            ) {
                Text(
                    compatibility.area,
                    fontSize = 14.sp,
                    fontWeight = FontWeight.Bold,
                    color = Color.Black
                )
                Text(
                    "Nota " + (compatibility.score ?: "—"),
                    fontSize = 12.sp,
                    color = Color.Gray
                )
                Text(
                    compatibility.detalhes,
                    fontSize = 11.sp,
                    color = Color.Gray
                )
            }
        }
    }
}

// Extension function para formatação
fun Double.toLocaleString(): String {
    return java.text.NumberFormat.getNumberInstance(java.util.Locale("pt", "BR")).format(this)
}
