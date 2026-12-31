package com.viabix.app.presentation.screens.login

import android.util.Log
import androidx.lifecycle.ViewModel
import androidx.lifecycle.viewModelScope
import com.viabix.app.data.api.RetrofitClient
import com.viabix.app.data.api.friendlyError
import com.viabix.app.data.api.friendlyConnectionError
import com.viabix.app.utils.TokenManager
import dagger.hilt.android.lifecycle.HiltViewModel
import kotlinx.coroutines.flow.MutableStateFlow
import kotlinx.coroutines.flow.StateFlow
import kotlinx.coroutines.flow.asStateFlow
import kotlinx.coroutines.flow.update
import kotlinx.coroutines.launch
import javax.inject.Inject

@HiltViewModel
class LoginViewModel @Inject constructor(
    private val tokenManager: TokenManager
) : ViewModel() {

    private val _loginState = MutableStateFlow(LoginState())
    val loginState: StateFlow<LoginState> = _loginState.asStateFlow()

    init {
        checkExistingToken()
    }

    private fun checkExistingToken() {
        viewModelScope.launch {
            val token = tokenManager.getToken()
            Log.d("LoginViewModel", "Iniciando checkExistingToken. Token encontrado: ${token != null}")
            if (token != null) {
                _loginState.update { it.copy(isLoggedIn = true) }
            }
        }
    }

    fun login(email: String, password: String, codigo: String = "") {
        if (email.isBlank() || password.isBlank()) {
            _loginState.update { it.copy(error = "Login e senha são obrigatórios") }
            return
        }

        viewModelScope.launch {
            _loginState.update { it.copy(isLoading = true, error = null) }
            Log.d("LoginViewModel", "Tentando autenticar usuário")

            try {
                val apiService = RetrofitClient.getApiService()
                val response = apiService.login(email.trim(), password, codigo.trim())

                Log.d("LoginViewModel", "Resposta recebida. Sucesso: ${response.isSuccessful}")

                if (response.isSuccessful) {
                    val body = response.body()
                    val token = body?.token
                    if (!token.isNullOrEmpty()) {
                        Log.d("LoginViewModel", "Token recebido com sucesso")
                        tokenManager.saveToken(token)
                        
                        val tenantIdStr = body.tenant?.id.orEmpty()
                        if (tenantIdStr.isNotBlank() && tenantIdStr != "null") {
                            tokenManager.saveTenantId(tenantIdStr)
                        }

                        // Salvar dados do usuário
                        val userName = body.user?.nome?.ifBlank { "Usuário" } ?: "Usuário"
                        val userLogin = body.user?.login?.ifBlank { email } ?: email
                        val userLevel = body.user?.nivel?.ifBlank { "user" } ?: "user"
                        tokenManager.saveUserData(userName, userLogin, userLevel)

                        _loginState.update { it.copy(isLoading = false, isLoggedIn = true, error = null) }
                    } else {
                        Log.e("LoginViewModel", "Token nulo ou vazio na resposta")
                        _loginState.update { it.copy(isLoading = false, error = body?.message?.takeIf { it.isNotBlank() } ?: "Erro na resposta do servidor") }
                    }
                } else {
                    Log.e("LoginViewModel", "Erro no login: ${response.code()}")
                    _loginState.update {
                        it.copy(
                            isLoading = false,
                            error = response.friendlyError("Credenciais inválidas")
                        )
                    }
                }
            } catch (e: Exception) {
                Log.e("LoginViewModel", "Exceção no login: ${e.message}", e)
                _loginState.update { it.copy(isLoading = false, error = e.friendlyConnectionError("fazer login")) }
            }
        }
    }

    fun logout() {
        Log.d("LoginViewModel", "Executando logout no LoginViewModel")
        // Resetamos o estado síncronamente para refletir na UI imediatamente
        _loginState.update { it.copy(isLoggedIn = false, isLoading = false, error = null) }
        
        viewModelScope.launch {
            tokenManager.clearToken()
            Log.d("LoginViewModel", "Token e dados limpos do DataStore")
        }
    }
}

data class LoginState(
    val isLoggedIn: Boolean = false,
    val isLoading: Boolean = false,
    val error: String? = null
)
