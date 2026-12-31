package com.viabix.app.presentation.screens.login

import com.viabix.app.BuildConfig
import androidx.compose.foundation.rememberScrollState
import androidx.compose.foundation.verticalScroll
import androidx.compose.foundation.background
import androidx.compose.foundation.layout.*
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.material3.*
import androidx.compose.runtime.*
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.text.font.FontWeight
import androidx.compose.ui.text.input.PasswordVisualTransformation
import androidx.compose.ui.unit.dp
import androidx.compose.ui.unit.sp
import androidx.hilt.navigation.compose.hiltViewModel

@Composable
fun LoginScreen(
    viewModel: LoginViewModel = hiltViewModel(),
    onLoginSuccess: () -> Unit
) {
    val loginState by viewModel.loginState.collectAsState()
    var demo by remember { mutableStateOf(BuildConfig.HOMOLOGACAO) }
    var emailInput by remember { mutableStateOf("") }
    var codigo by remember { mutableStateOf("") }
    var passwordInput by remember { mutableStateOf("") }

    LaunchedEffect(loginState.isLoggedIn) {
        if (loginState.isLoggedIn) {
            onLoginSuccess()
        }
    }

    Box(
        modifier = Modifier
            .fillMaxSize()
            .background(Color(0xFF1d7a4a)),
        contentAlignment = Alignment.Center
    ) {
        Card(
            modifier = Modifier
                .fillMaxWidth(0.85f)
                .padding(16.dp),
            shape = RoundedCornerShape(16.dp),
            colors = CardDefaults.cardColors(containerColor = Color.White)
        ) {
            Column(
                modifier = Modifier.verticalScroll(rememberScrollState()).padding(if (BuildConfig.HOMOLOGACAO) 24.dp else 32.dp),
                horizontalAlignment = Alignment.CenterHorizontally,
                verticalArrangement = Arrangement.spacedBy(16.dp)
            ) {
                Text(
                    "Viabix",
                    fontSize = 32.sp,
                    fontWeight = FontWeight.Bold,
                    color = Color(0xFF1d7a4a)
                )

                if (BuildConfig.HOMOLOGACAO) {
                    Text("Use apenas e-mails e senhas de teste neste aparelho.")
                    TextButton(onClick = { demo = !demo; passwordInput = "" }) {
                        Text(if (BuildConfig.HOMOLOGACAO && demo) "Entrar com e-mail da equipe" else "Usar administrador de teste")
                    }
                }
                if (BuildConfig.HOMOLOGACAO && demo) {
                    Text("Homologação local", style = MaterialTheme.typography.titleMedium)
                    Text("Teste a ANVI HML-001 e o projeto vinculado. Os dados são fictícios e ficam neste aparelho. Não é preciso informar senha.")
                } else {
                    Text(
                        "Sistema Industrial",
                        fontSize = 14.sp,
                        color = Color.Gray
                    )

                    Spacer(modifier = Modifier.height(24.dp))

                    TextField(
                        value = emailInput,
                        onValueChange = { emailInput = it },
                        label = { Text("E-mail de acesso") },
                        modifier = Modifier.fillMaxWidth(),
                        singleLine = true,
                        colors = TextFieldDefaults.colors(
                            focusedContainerColor = Color(0xFFF5F5F5),
                            unfocusedContainerColor = Color(0xFFF5F5F5),
                            focusedIndicatorColor = Color(0xFF1d7a4a),
                            unfocusedIndicatorColor = Color.Gray.copy(alpha = 0.3f)
                        ),
                        shape = RoundedCornerShape(8.dp)
                    )

                    TextField(
                        value = passwordInput,
                        onValueChange = { passwordInput = it },
                        label = { Text("Senha") },
                        modifier = Modifier.fillMaxWidth(),
                        singleLine = true,
                        visualTransformation = PasswordVisualTransformation(),
                        colors = TextFieldDefaults.colors(
                            focusedContainerColor = Color(0xFFF5F5F5),
                            unfocusedContainerColor = Color(0xFFF5F5F5),
                            focusedIndicatorColor = Color(0xFF1d7a4a),
                            unfocusedIndicatorColor = Color.Gray.copy(alpha = 0.3f)
                        ),
                        shape = RoundedCornerShape(8.dp)
                    )

                }

                if (!BuildConfig.HOMOLOGACAO) {
                    TextField(value = codigo, onValueChange = { codigo = it.take(20) },
                        label = { Text("Código 2FA (se ativado)") }, singleLine = true,
                        visualTransformation = PasswordVisualTransformation(),
                        modifier = Modifier.fillMaxWidth())
                }
                if (loginState.error != null) {
                    Text(
                        loginState.error ?: "",
                        color = Color.Red,
                        fontSize = 12.sp,
                        modifier = Modifier.fillMaxWidth()
                    )
                }

                Button(
                    onClick = {
                        if (BuildConfig.HOMOLOGACAO && demo) viewModel.login("demo", "local")
                        else viewModel.login(emailInput, passwordInput, codigo)
                    },
                    modifier = Modifier
                        .fillMaxWidth()
                        .height(48.dp),
                    colors = ButtonDefaults.buttonColors(
                        containerColor = Color(0xFF1d7a4a)
                    ),
                    enabled = !loginState.isLoading
                ) {
                    if (loginState.isLoading) {
                        CircularProgressIndicator(
                            modifier = Modifier.size(20.dp),
                            color = Color.White,
                            strokeWidth = 2.dp
                        )
                    } else {
                        Text(if (BuildConfig.HOMOLOGACAO && demo) "Entrar no teste" else "Entrar", color = Color.White, fontSize = 16.sp, fontWeight = FontWeight.Bold)
                    }
                }
            }
        }
    }
}
