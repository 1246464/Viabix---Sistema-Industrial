# Administração Master do Via Bix

Acesse /master.html, em HTTPS. O Master usa uma tabela própria, cookie separado, senha exclusiva e TOTP obrigatório. Ele não ocupa vaga, não representa um usuário de empresa e não possui plano. Somente o painel de administração global aceita essa identidade. As permissões Admin SaaS preexistentes continuam como configuradas.

## Primeiro acesso

O operador autorizado gera um convite aleatório de 32 bytes, codificado em hexadecimal. Entregue o convite por um canal privado. O servidor recebe apenas SHA-256 do e-mail em minúsculas, uma quebra de linha LF e o convite, sem quebra final, em hexadecimal. Passe o resumo pela entrada padrão de php scripts/master-convite.php após a migração BD/master.sql. O utilitário se recusa a substituir o Master. O convite expira em 72 horas.

Em Primeiro acesso com convite, informe e-mail e convite. Registre a chave no autenticador como TOTP de seis dígitos, 30 segundos. Guarde uma cópia de recuperação da chave em cofre separado da senha. Escolha uma senha exclusiva de pelo menos 14 caracteres e confirme o código. A ativação invalida o convite. Cada novo login substitui a sessão anterior. A sessão dura no máximo quatro horas, com limite de 15 minutos de inatividade.

## Operação

Mantenha o backup da chave VIABIX_MFA_KEY protegido junto à estratégia de recuperação. A tabela plataforma_auditoria registra acessos e ações administrativas. Em caso de perda ou incidente, o operador do servidor pode revogar a sessão e bloquear a identidade com UPDATE plataforma_master SET ativo=0,versao=NULL WHERE id=1. A recuperação exige verificação do proprietário pelo operador. Não existe cadastro público, senha padrão nem redefinição usando o e-mail de uma empresa.
