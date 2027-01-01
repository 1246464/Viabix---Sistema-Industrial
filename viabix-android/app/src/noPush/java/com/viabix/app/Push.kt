package com.viabix.app
import android.content.Context
import androidx.compose.runtime.Composable

object Push {
    fun initialize(context: Context) = Unit
    fun logout(context: Context, jwt: String?) = Unit
}
@Composable fun PushBell() = Unit
