<?php
require_once 'config.php';

header('Content-Type: application/json; charset=utf-8');

$user = viabixRequireAuthenticatedSession();
viabixEnsureBillingSchema();

$tenantId = $user['tenant_id'] ?? viabixCurrentTenantId();
$subscription = viabixGetCurrentSubscriptionRecord($tenantId);
$tenantContext = viabixGetTenantContext($tenantId);
if ($subscription) $subscription['fim_vigencia'] = viabixFimEfetivo($subscription);

function subscriptionDaysUntil($dateValue) {
    if (!$dateValue) {
        return null;
    }

    try {
        $target = new DateTimeImmutable($dateValue);
        $today = new DateTimeImmutable('today');
        return (int) $today->diff($target)->format('%r%a');
    } catch (Throwable $e) {
        return null;
    }
}

if (!$subscription) {
    echo json_encode([
        'success' => true,
        'tenant_id' => $tenantId,
        'tenant' => [
            'id' => $tenantId,
            'nome' => $tenantContext['tenant_nome'] ?? null,
            'status' => $tenantContext['tenant_status'] ?? null,
        ],
        'billing_providers' => viabixGetBillingProviderAvailability(),
        'subscription' => null,
        'message' => 'Nenhuma assinatura encontrada para a conta atual.'
    ]);
    exit;
}

echo json_encode([
    'success' => true,
    'tenant_id' => $tenantId,
    'tenant' => [
        'id' => $tenantId,
        'nome' => $tenantContext['tenant_nome'] ?? null,
        'status' => $tenantContext['tenant_status'] ?? null,
    ],
    'billing_providers' => viabixGetBillingProviderAvailability(),
    'subscription' => [
        'id' => $subscription['id'],
        'status' => $subscription['status'],
        'gateway' => $subscription['gateway'],
        'cycle' => $subscription['ciclo'],
        'quantity_users' => $subscription['quantidade_usuarios_contratados'],
        'amount' => (float) $subscription['valor_contratado'],
        'trial_until' => $subscription['trial_ate'],
        'starts_at' => $subscription['inicio_vigencia'],
        'ends_at' => $subscription['fim_vigencia'],
        'days_remaining' => subscriptionDaysUntil($subscription['status'] === 'trial' ? $subscription['trial_ate'] : $subscription['fim_vigencia']),
        'commercial_state' => empty($tenantContext['subscription_current']) ? 'payment_required'
            : ($subscription['status'] === 'trial' ? 'trial' : 'active'),
        'plan' => [
            'id' => $subscription['plan_id'],
            'code' => $subscription['plan_code'],
            'name' => $subscription['plan_name'],
            'monthly_price' => (float) $subscription['preco_mensal'],
            'annual_price' => (float) $subscription['preco_anual'],
            'limits' => [
                'users' => $subscription['limite_usuarios'] !== null ? (int) $subscription['limite_usuarios'] : null,
                'anvis_monthly' => $subscription['limite_anvis_mensal'] !== null ? (int) $subscription['limite_anvis_mensal'] : null,
                'active_projects' => $subscription['limite_projetos_ativos'] !== null ? (int) $subscription['limite_projetos_ativos'] : null,
            ],
            'features' => [
                'modulo_anvi' => (bool) $subscription['permite_modulo_anvi'],
                'modulo_projetos' => (bool) $subscription['permite_modulo_projetos'],
                'exportacao' => (bool) $subscription['permite_exportacao'],
                'api' => $tenantContext['features']['api'],
                'sso' => (bool) $subscription['permite_sso'],
            ]
        ]
    ]
]);
?>
