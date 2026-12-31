package com.viabix.app.presentation

import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import kotlinx.coroutines.delay

internal fun buscaPendente(termo: String, pagina: Int, total: Int): Boolean =
    termo.isNotBlank() && pagina < total

// Carregar as demais páginas durante uma pesquisa. Uma falha precisa ser
// mostrada ao usuário, sem repetir automaticamente uma requisição com erro.
@Composable
internal fun buscarProximasPaginas(
    termo: String, pagina: Int, total: Int, carregando: Boolean,
    erro: String?, carregar: () -> Unit
): Boolean {
    val pendente = buscaPendente(termo, pagina, total)
    LaunchedEffect(termo, pagina, total, carregando, erro) {
        if (pendente && erro == null && !carregando) {
            delay(250)
            carregar()
        }
    }
    return pendente
}
