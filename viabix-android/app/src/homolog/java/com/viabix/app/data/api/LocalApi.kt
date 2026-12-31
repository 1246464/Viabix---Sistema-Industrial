package com.viabix.app.data.api

import com.google.gson.Gson
import com.google.gson.JsonObject
import com.viabix.app.presentation.screens.home.*
import com.viabix.app.presentation.screens.viabilidade.DashboardViabilidadeResponse
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.sync.Mutex
import kotlinx.coroutines.sync.withLock
import kotlinx.coroutines.withContext
import okhttp3.ResponseBody.Companion.toResponseBody
import retrofit2.Response

internal fun JsonObject.str(key: String) = get(key)?.takeIf { it.isJsonPrimitive }?.asString.orEmpty()
internal fun JsonObject.obj(key: String) = get(key)?.takeIf { it.isJsonObject }?.asJsonObject
internal fun JsonObject.records() = entrySet().map { it.value.asJsonObject }

internal class LocalApi(
    private val read: () -> String?,
    private val write: (String) -> Unit
) : ViabixApiService {
    private val gson = Gson()
    private val mutex = Mutex()
    private val leaders = listOf(ProjectLeader(1, "Ana Demo"), ProjectLeader(2, "João Demo"))

    private suspend fun <T> access(save: Boolean = false, permission: String = "edit", block: (JsonObject) -> Response<T>) =
        withContext(Dispatchers.IO) {
            mutex.withLock {
                val db = gson.fromJson(read() ?: SAMPLE, JsonObject::class.java)
                val role = db.activeMember()?.nivel
                val allowed = when (permission) {
                    "login" -> true
                    "admin" -> role == "admin"
                    else -> role != null && (!save || role in listOf("usuario", "admin"))
                }
                val result = if (allowed) block(db) else reject<T>("Acesso restrito.", 403)
                if (save && result.isSuccessful) write(db.toString())
                result
            }
        }

    private fun <T> reject(message: String, code: Int = 409): Response<T> =
        Response.error(code, gson.toJson(mapOf("message" to message)).toResponseBody())

    private val JsonObject.anvis get() = getAsJsonObject("anvis")
    private val JsonObject.projects get() = getAsJsonObject("projects")

    override suspend fun login(login: String, password: String, codigo: String): Response<LoginResponse> = access(true, "login") { db ->
        val member = db.authenticate(login, password) ?: return@access reject("Conta de teste inválida.", 401)
        db.addProperty("session", member.id)
        Response.success(LoginResponse(success = true, token = "demo-local-" + member.id,
            user = LoginUser(member.id, member.email ?: "demo", member.nome, member.nivel),
            tenant = LoginTenant("1", "Empresa fictícia", "active")))
    }

    override suspend fun team() = access(permission = "admin") { db -> Response.success(db.teamInfo()) }

    override suspend fun createMember(member: TeamEdit) = change { it.editMember(member.copy(id = null)) }
    override suspend fun updateMember(member: TeamEdit) = change {
        if (member.id == null) "Informe o usuário." else it.editMember(member)
    }
    override suspend fun changeStatus(status: TeamStatus) = change { it.setActive(status) }

    private suspend fun change(edit: (JsonObject) -> String?): Response<OperationResponse> = access(true, "admin") { db ->
        val error = edit(db)
        if (error != null) reject(error, 422) else Response.success(OperationResponse(true))
    }

    override suspend fun getDashboardStats() = access { db ->
        val projects = db.projects.records()
        val links = projects.filter { it.str("anviId").isNotBlank() }
        val percent = if (projects.isEmpty()) 0 else links.size * 100 / projects.size
        Response.success(DashboardStatsResponse(
            success = true, anvis = db.anvis.size(), projetos = projects.size, usuarios = db.teamInfo().quota.used,
            lideres = leaders.size, vinculos = links.size,
            dashboard_operacional = DashboardOperacional(
                health = DashboardHealth(percent, "Projetos vinculados", "Somente dados deste aparelho"),
                prioridades = links.map { project ->
                    DashboardInsight(project.str("projectName"), "ANVI " + project.str("anviNumber"),
                        actionLabel = "Ver diagnóstico",
                        actionUrl = "/dashboard_viabilidade.html?anvi_id=" + project.str("anviId"))
                }
            )
        ))
    }

    override suspend fun getAnvis(page: Int, limit: Int) = access { db ->
        val all = db.anvis.records().asReversed()
        val items = all.drop((page - 1) * limit).take(limit).map {
            gson.fromJson(it, AnviSummary::class.java).copy(dataAnvi = it.str("dataANVI"))
        }
        Response.success(AnviListResponse(items, all.size, page, limit, maxOf(1, (all.size + limit - 1) / limit)))
    }

    override suspend fun getAnvi(id: String): Response<JsonObject> = access { db ->
        Response.success(db.anvis.obj(id) ?: return@access reject("ANVI inexistente.", 404))
    }

    override suspend fun saveAnvi(anvi: JsonObject): Response<OperationResponse> = access(true) { db ->
        val id = anvi.str("id")
        val old = db.anvis.obj(id)
        val number = anvi.str("numero")
        val revision = anvi.str("revisao")
        if (id.isBlank() || number.isBlank() || revision.isBlank()) return@access reject("ANVI incompleta.")
        if ((old == null) != (anvi.str("operacao") == "criar") ||
            (old != null && old.str("versao") != anvi.str("versao"))) {
            return@access reject("Reabra a ANVI antes de salvar.")
        }
        if (db.anvis.records().any { it.str("id") != id && it.str("numero").equals(number, true) &&
                it.str("revisao").equals(revision, true) }) return@access reject("Revisão já cadastrada.")
        val version = (old?.get("versao")?.asInt ?: 0) + 1
        db.anvis.add(id, anvi.deepCopy().apply { addProperty("versao", version) })
        db.projects.records().filter { it.str("anviId") == id }.forEach {
            if (it.str("anviNumber") != number || it.str("anviRevision") != revision) {
                it.addProperty("anviNumber", number)
                it.addProperty("anviRevision", revision)
                it.addProperty("projectVersion", it.get("projectVersion").asInt + 1)
            }
        }
        Response.success(OperationResponse(true, versao = version))
    }

    override suspend fun deleteAnvi(request: DeleteAnviRequest): Response<OperationResponse> = access(true, "admin") { db ->
        if (db.projects.records().any { it.str("anviId") == request.id }) return@access reject("ANVI vinculada a um projeto.")
        db.anvis.remove(request.id) ?: return@access reject("ANVI inexistente.", 404)
        Response.success(OperationResponse(true))
    }

    override suspend fun getDashboardViabilidade(anviId: String): Response<DashboardViabilidadeResponse> = access { db ->
        val anvi = db.anvis.obj(anviId) ?: run {
            val matches = db.anvis.records().filter { it.str("numero").equals(anviId.trim(), true) }
            if (matches.size > 1) return@access reject("Abra a revisão desejada pela lista de ANVIs.")
            matches.singleOrNull() ?: return@access reject("ANVI inexistente.", 404)
        }
        val project = db.projects.records().singleOrNull { it.str("anviId") == anvi.str("id") }
        Response.success(localReport(anvi, project))
    }

    override suspend fun getProjects(action: String, page: Int, limit: Int) = access { db ->
        val all = db.projects.records().asReversed()
        val items = all.drop((page - 1) * limit).take(limit).map { gson.fromJson(it, ProjectSummary::class.java) }
        Response.success(ProjectListResponse(true, data = items, total = all.size, page = page,
            totalPages = maxOf(1, (all.size + limit - 1) / limit)))
    }

    override suspend fun getProject(projectId: Int, action: String): Response<ProjectDetailResponse> = access { db ->
        val project = db.projects.obj(projectId.toString()) ?: return@access reject("Projeto inexistente.", 404)
        Response.success(ProjectDetailResponse(true, data = project))
    }

    override suspend fun getProjectLeaders(action: String) =
        Response.success(ProjectLeaderListResponse(true, data = leaders))

    override suspend fun saveProject(projectJson: String, action: String): Response<OperationResponse> = access(true) { db ->
        val project = gson.fromJson(projectJson, JsonObject::class.java)
        val id = project.str("id").toIntOrNull()
        val old = id?.let { db.projects.obj(it.toString()) }
        if (id != null && (old == null || old.str("projectVersion") != project.str("projectVersion"))) {
            return@access reject("Reabra o projeto antes de salvar.")
        }
        val number = project.str("anviNumber")
        val revision = project.str("anviRevision")
        project.remove("anviId")
        if (number.isNotBlank()) {
            val anvi = db.anvis.records().singleOrNull { it.str("numero").equals(number, true) &&
                (revision.isBlank() || it.str("revisao").equals(revision, true)) }
                ?: return@access reject("Confira o número e a revisão da ANVI.")
            if (db.projects.records().any { it !== old && it.str("anviId") == anvi.str("id") }) {
                return@access reject("Esta revisão já está vinculada a outro projeto.")
            }
            project.addProperty("anviId", anvi.str("id"))
            project.addProperty("anviRevision", anvi.str("revisao"))
        }
        val history = old?.obj("historicoMensal") ?: JsonObject()
        project.obj("realizado")?.let { measurement ->
            val month = measurement.str("competencia")
            if (!month.matches(Regex("[1-9][0-9]{3}-(0[1-9]|1[0-2])"))) return@access reject("Mês inválido.")
            history.add(month, measurement)
        }
        project.add("historicoMensal", history)
        history.entrySet().maxByOrNull { it.key }?.let { project.add("realizado", it.value) }
        val key = id ?: db.get("nextId").asInt.also { db.addProperty("nextId", it + 1) }
        project.addProperty("id", key)
        project.addProperty("projectVersion", (old?.get("projectVersion")?.asInt ?: 0) + 1)
        db.projects.add(key.toString(), project)
        Response.success(OperationResponse(true, insertId = key.takeIf { id == null }, updatedId = id))
    }

    override suspend fun deleteProject(projectId: Int, action: String): Response<OperationResponse> = access(true, "admin") { db ->
        db.projects.remove(projectId.toString()) ?: return@access reject("Projeto inexistente.", 404)
        Response.success(OperationResponse(true))
    }

    override suspend fun getSubscription() = Response.success(SubscriptionResponse(true,
        tenant = SubscriptionTenant("1", "Empresa fictícia", "active"),
        subscription = Subscription("1", "active", "Simulação", "monthly",
            plan = SubscriptionPlan("starter", "Starter local", limits = PlanLimits(users = LOCAL_LIMIT), features = PlanFeatures(anvi = true, projects = true)))))

    override suspend fun getInvoices(limit: Int) = Response.success(InvoicesResponse(true,
        invoices = listOf(Invoice(1, "TESTE-001", "paid", 100.0, 100.0, planName = "Teste local")).take(limit)))
}

private const val SAMPLE = """
{"nextId":2,"anvis":{"HML-001_00":{
 "id":"HML-001_00","numero":"HML-001","revisao":"00","versao":1,"cliente":"Fábrica Demo",
 "projeto":"Suporte de motor","produto":"Suporte de aço","status":"em-andamento",
 "dataANVI":"2025-11-01","volumeMensal":10,
 "financeiro":{"custos":{"custo_total_mensal":1000,"custo_unitario":100},
 "receitas":{"receita_mensal":1500,"preco_sugerido":150,"lucro_liquido_mensal":300},
 "investimentos":{"investimento_total":2000}}
}},"projects":{"1":{
 "id":1,"projectVersion":1,"cliente":"Fábrica Demo","projectName":"Suporte de motor","codigo":"HML-P01",
 "leaderId":"1","projectLeader":"Ana Demo","anviId":"HML-001_00","anviNumber":"HML-001","anviRevision":"00",
 "status":"Pendente","tasks":{},"historicoMensal":{
 "2025-12":{"competencia":"2025-12","custo_real":1300,"volume_real":8,"receita_real":1600,"lucro_liquido_real":80,"investimento_real":2000},
 "2026-01":{"competencia":"2026-01","custo_real":900,"volume_real":12,"receita_real":2400,"lucro_liquido_real":320,"investimento_real":2500}
}}}}
"""
