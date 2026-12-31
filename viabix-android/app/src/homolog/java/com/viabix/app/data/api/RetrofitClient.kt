package com.viabix.app.data.api

import android.content.Context
import android.util.AtomicFile
import java.io.File

/** Substitui o cliente de rede exclusivamente na variante homolog. */
object RetrofitClient {
    private lateinit var service: ViabixApiService

    fun initialize(context: Context) {
        val file = AtomicFile(File(context.noBackupFilesDir, "homologacao.json"))
        service = LocalApi(
            read = {
                try {
                    file.readFully().toString(Charsets.UTF_8)
                } catch (_: java.io.FileNotFoundException) {
                    null
                }
            },
            write = { json ->
                val stream = file.startWrite()
                try {
                    stream.write(json.toByteArray())
                    file.finishWrite(stream)
                } catch (error: Exception) {
                    file.failWrite(stream)
                    throw error
                }
            }
        )
    }

    fun getApiService(): ViabixApiService = service
}
