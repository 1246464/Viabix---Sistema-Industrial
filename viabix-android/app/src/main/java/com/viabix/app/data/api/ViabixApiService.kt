package com.viabix.app.data.api

import com.google.gson.JsonObject
import com.viabix.app.presentation.screens.home.DashboardStatsResponse
import com.viabix.app.presentation.screens.viabilidade.DashboardViabilidadeResponse
import retrofit2.Response
import retrofit2.http.*

interface ViabixApiService {
    @FormUrlEncoded
    @POST("api/login.php")
    suspend fun login(
        @Field("email") login: String,
        @Field("password") password: String,
        @Field("codigo") codigo: String = ""
    ): Response<LoginResponse>

    @GET("api/usuarios.php?equipe=1")
    suspend fun team(): Response<TeamResponse>

    @POST("api/usuarios.php")
    suspend fun createMember(@Body member: TeamEdit): Response<OperationResponse>

    @PUT("api/usuarios.php")
    suspend fun updateMember(@Body member: TeamEdit): Response<OperationResponse>

    @PATCH("api/usuarios.php")
    suspend fun changeStatus(@Body status: TeamStatus): Response<OperationResponse>

    @GET("api/estatisticas.php")
    suspend fun getDashboardStats(): Response<DashboardStatsResponse>

    @GET("api/anvi.php")
    suspend fun getAnvis(
        @Query("page") page: Int = 1,
        @Query("limit") limit: Int = 100
    ): Response<AnviListResponse>

    @GET("api/anvi.php")
    suspend fun getAnvi(@Query("id") id: String): Response<JsonObject>

    @POST("api/anvi.php")
    suspend fun saveAnvi(@Body anvi: JsonObject): Response<OperationResponse>

    @HTTP(method = "DELETE", path = "api/anvi.php", hasBody = true)
    suspend fun deleteAnvi(@Body request: DeleteAnviRequest): Response<OperationResponse>

    @GET("api/dashboard_viabilidade_simple.php")
    suspend fun getDashboardViabilidade(
        @Query("anvi_id") anviId: String
    ): Response<DashboardViabilidadeResponse>

    @FormUrlEncoded
    @POST("Controle_de_projetos/api_mysql.php")
    suspend fun getProjects(
        @Field("action") action: String = "getProjects",
        @Field("page") page: Int = 1,
        @Field("limit") limit: Int = 100
    ): Response<ProjectListResponse>

    @FormUrlEncoded
    @POST("Controle_de_projetos/api_mysql.php")
    suspend fun getProject(
        @Field("projectId") projectId: Int,
        @Field("action") action: String = "getProject"
    ): Response<ProjectDetailResponse>

    @FormUrlEncoded
    @POST("Controle_de_projetos/api_mysql.php")
    suspend fun getProjectLeaders(
        @Field("action") action: String = "getLeaders"
    ): Response<ProjectLeaderListResponse>

    @FormUrlEncoded
    @POST("Controle_de_projetos/api_mysql.php")
    suspend fun saveProject(
        @Field("project") projectJson: String,
        @Field("action") action: String = "saveProject"
    ): Response<OperationResponse>

    @FormUrlEncoded
    @POST("Controle_de_projetos/api_mysql.php")
    suspend fun deleteProject(
        @Field("projectId") projectId: Int,
        @Field("action") action: String = "deleteProject"
    ): Response<OperationResponse>

    @GET("api/subscription_current.php")
    suspend fun getSubscription(): Response<SubscriptionResponse>

    @GET("api/billing_invoices.php")
    suspend fun getInvoices(@Query("limit") limit: Int = 50): Response<InvoicesResponse>
}
