package com.viabix.app.presentation

// Na entrada brasileira o ponto de milhar só é aceito junto da vírgula decimal.
private val valorSimples = Regex("""-?[0-9]+([.,][0-9]{1,2})?""")
private val valorAgrupado = Regex("""-?[0-9]{1,3}(\.[0-9]{3})+,[0-9]{1,2}""")

internal fun String.valorMonetario(): Double? {
    val entrada = trim().replace('−', '-')
    val valor = when {
        valorSimples.matches(entrada) -> entrada
        valorAgrupado.matches(entrada) -> entrada.replace(".", "")
        else -> return null
    }
    return valor.replace(',', '.').toDoubleOrNull()?.takeIf { it.isFinite() }
}
