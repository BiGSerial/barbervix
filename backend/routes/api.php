<?php

use App\Http\Controllers\Api\V1\AccountController;
use App\Http\Controllers\Api\V1\AccountingExportController;
use App\Http\Controllers\Api\V1\AdjustmentController;
use App\Http\Controllers\Api\V1\AgendaController;
use App\Http\Controllers\Api\V1\AppointmentController;
use App\Http\Controllers\Api\V1\AuditLogController;
use App\Http\Controllers\Api\V1\AuthController;
use App\Http\Controllers\Api\V1\BrandingController;
use App\Http\Controllers\Api\V1\CashController;
use App\Http\Controllers\Api\V1\CheckoutController;
use App\Http\Controllers\Api\V1\ClientAreaController;
use App\Http\Controllers\Api\V1\ClientController;
use App\Http\Controllers\Api\V1\ClosingController;
use App\Http\Controllers\Api\V1\CommissionController;
use App\Http\Controllers\Api\V1\ConsumptionController;
use App\Http\Controllers\Api\V1\ContractController;
use App\Http\Controllers\Api\V1\CounterpartyController;
use App\Http\Controllers\Api\V1\DemoController;
use App\Http\Controllers\Api\V1\DisplayController;
use App\Http\Controllers\Api\V1\DisplayPromotionController;
use App\Http\Controllers\Api\V1\DocumentController;
use App\Http\Controllers\Api\V1\FinanceBillController;
use App\Http\Controllers\Api\V1\FinanceRecurringController;
use App\Http\Controllers\Api\V1\FinanceReportController;
use App\Http\Controllers\Api\V1\FiscalEntityController;
use App\Http\Controllers\Api\V1\HomeController;
use App\Http\Controllers\Api\V1\InvitationController;
use App\Http\Controllers\Api\V1\InvitationResponseController;
use App\Http\Controllers\Api\V1\JoinRequestController;
use App\Http\Controllers\Api\V1\KingHostWebhookController;
use App\Http\Controllers\Api\V1\LedgerController;
use App\Http\Controllers\Api\V1\MeController;
use App\Http\Controllers\Api\V1\MemberController;
use App\Http\Controllers\Api\V1\MercadoPagoWebhookController;
use App\Http\Controllers\Api\V1\MyRequestsController;
use App\Http\Controllers\Api\V1\NfseController;
use App\Http\Controllers\Api\V1\OfflineController;
use App\Http\Controllers\Api\V1\OwnScheduleController;
use App\Http\Controllers\Api\V1\PaymentIntegrationController;
use App\Http\Controllers\Api\V1\PaymentMethodController;
use App\Http\Controllers\Api\V1\PayoutController;
use App\Http\Controllers\Api\V1\PhotoController;
use App\Http\Controllers\Api\V1\PlatformBillingController;
use App\Http\Controllers\Api\V1\PlatformMonitoringController;
use App\Http\Controllers\Api\V1\PlatformOrganizationController;
use App\Http\Controllers\Api\V1\PreferencesController;
use App\Http\Controllers\Api\V1\ProductController;
use App\Http\Controllers\Api\V1\ProfessionalController;
use App\Http\Controllers\Api\V1\ProfessionalSpaceController;
use App\Http\Controllers\Api\V1\PublicCheckInController;
use App\Http\Controllers\Api\V1\PublicCheckoutController;
use App\Http\Controllers\Api\V1\PublicInvitationController;
use App\Http\Controllers\Api\V1\PublicSiteController;
use App\Http\Controllers\Api\V1\QueueController;
use App\Http\Controllers\Api\V1\RealtimeController;
use App\Http\Controllers\Api\V1\ReceivableController;
use App\Http\Controllers\Api\V1\ReconciliationController;
use App\Http\Controllers\Api\V1\ReportController;
use App\Http\Controllers\Api\V1\RoleController;
use App\Http\Controllers\Api\V1\ServiceController;
use App\Http\Controllers\Api\V1\SiteController;
use App\Http\Controllers\Api\V1\StationController;
use App\Http\Controllers\Api\V1\TabController;
use App\Http\Controllers\Api\V1\TimeBlockController;
use App\Http\Controllers\Api\V1\TimeOffRequestController;
use App\Http\Controllers\Api\V1\TvController;
use App\Http\Controllers\Api\V1\UnitController;
use App\Http\Controllers\Api\V1\UnitHoursController;
use App\Http\Middleware\EnsurePasswordChanged;
use App\Http\Middleware\EnsurePlatformAdmin;
use App\Http\Middleware\ResolveOrganization;
use App\Http\Middleware\ResolveSiteOrganization;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->group(function () {
    Route::post('auth/login', [AuthController::class, 'login'])->middleware('throttle:login');

    // 1.37: conta própria, nova senha, página pública da barbearia e área do cliente.
    Route::middleware('throttle:signup')->group(function () {
        Route::post('auth/signup', [AccountController::class, 'signup']);
        Route::post('auth/forgot-password', [AccountController::class, 'forgot']);
        Route::post('public/sites/{subdomain}/clients', [PublicSiteController::class, 'signup']);
        Route::post('public/sites/{subdomain}/client-login', [PublicSiteController::class, 'requestLogin']);
    });
    Route::middleware('throttle:invite')->group(function () {
        Route::post('auth/signup/confirm', [AccountController::class, 'confirm']);
        Route::post('auth/reset-password', [AccountController::class, 'reset']);
        Route::post('public/client/confirm', [PublicSiteController::class, 'confirmSignup']);
        Route::post('public/client/session', [PublicSiteController::class, 'openSession']);
    });
    Route::middleware('throttle:site')->group(function () {
        Route::get('public/site-host', [PublicSiteController::class, 'host']);
        Route::get('public/sites/{subdomain}', [PublicSiteController::class, 'show']);
        Route::get('public/sites/{subdomain}/logo', [PublicSiteController::class, 'logo']);
        Route::get('public/sites/{subdomain}/manifest.webmanifest', [PublicSiteController::class, 'manifest']);
    });
    Route::prefix('client')->middleware('throttle:client-area')->group(function () {
        Route::get('me', [ClientAreaController::class, 'me']);
        Route::patch('me', [ClientAreaController::class, 'update']);
        Route::post('deletion', [ClientAreaController::class, 'deletion']);
        Route::post('logout', [ClientAreaController::class, 'logout']);
    });

    // Qual barbearia o endereço mostra (ADR-0008): marca pública da tela de entrada.
    Route::get('site', SiteController::class)->middleware('throttle:checkin');

    // Rotas públicas que acham a barbearia pelo endereço (ADR-0008).
    Route::middleware(ResolveSiteOrganization::class)->group(function () {
        // Check-in pelo link do agendamento (sem login; o link assinado é a credencial).
        Route::get('public/check-in/{token}', [PublicCheckInController::class, 'show'])->middleware('throttle:checkin');
        Route::post('public/check-in/{token}', [PublicCheckInController::class, 'store'])->middleware('throttle:checkin');

        // Convite de equipe pelo link do e-mail (1.1c): o código do link é a credencial.
        Route::middleware('throttle:invite')->group(function () {
            Route::get('public/invitations/{token}', [PublicInvitationController::class, 'show']);
            Route::post('public/invitations/{token}/register', [PublicInvitationController::class, 'register']);
            Route::post('public/invitations/{token}/decline', [PublicInvitationController::class, 'decline']);
        });

        // Autoatendimento do pagamento (1.33d): o link é a credencial.
        Route::middleware('throttle:checkin')->group(function () {
            Route::get('public/checkout/{token}', [PublicCheckoutController::class, 'show']);
            Route::post('public/checkout/{token}', [PublicCheckoutController::class, 'start']);
            Route::post('public/checkout/{token}/ready', [PublicCheckoutController::class, 'ready']);
            Route::post('public/checkout/{token}/cancel', [PublicCheckoutController::class, 'cancel']);
        });

        // TV do painel: pareamento por código e token de aparelho (sem sessão de pessoa).
        Route::post('tv/pair', [TvController::class, 'pair'])->middleware('throttle:tv-pair');
        Route::middleware('throttle:tv')->group(function () {
            Route::get('tv/state', [TvController::class, 'state']);
            Route::get('tv/logo', [TvController::class, 'logo']);
            Route::post('tv/realtime/auth', [TvController::class, 'realtimeAuth']);
        });
        Route::middleware('throttle:tv-media')->group(function () {
            Route::get('tv/promotions/{promotion}/image', [TvController::class, 'promotionImage'])->whereUuid('promotion');
            Route::get('tv/calls/{visit}/client-photo', [TvController::class, 'clientPhoto'])->whereUuid('visit');
        });
    });
    Route::get('realtime/config', [RealtimeController::class, 'config']);
    // Notificações do Mercado Pago (1.33c): assinatura x-signature; a barbearia vem da rota central.
    Route::post('webhooks/mercadopago', MercadoPagoWebhookController::class)->middleware('throttle:webhook');
    // 1.40 (M3): devoluções de e-mail avisadas pela KingHost (segredo no endereço).
    Route::post('webhooks/kinghost/{token}', KingHostWebhookController::class)->where('token', '[A-Za-z0-9_-]{16,128}')->middleware('throttle:webhook');
    // Foto de perfil: só com link assinado e com validade (1.19b, P3).
    Route::get('photos/{user}', [PhotoController::class, 'show'])->whereUuid('user')->middleware('signed:relative')->name('photos.show');

    Route::middleware('auth:sanctum')->group(function () {
        Route::post('auth/logout', [AuthController::class, 'logout']);
        Route::post('auth/password', [AuthController::class, 'changePassword'])->middleware('throttle:sensitive');
        Route::get('me', MeController::class);

        // Painel Vixforge (S3): só administradores da plataforma; os demais recebem 404.
        Route::prefix('platform')->middleware([EnsurePlatformAdmin::class, 'throttle:platform'])->group(function () {
            Route::get('organizations', [PlatformOrganizationController::class, 'index']);
            Route::post('organizations', [PlatformOrganizationController::class, 'store']);
            Route::get('subdomain-check', [PlatformOrganizationController::class, 'checkSubdomain']);
            Route::patch('organizations/{organization}', [PlatformOrganizationController::class, 'update'])->whereUuid('organization');
            Route::post('organizations/{organization}/suspend', [PlatformOrganizationController::class, 'suspend'])->whereUuid('organization');
            Route::post('organizations/{organization}/reactivate', [PlatformOrganizationController::class, 'reactivate'])->whereUuid('organization');
            Route::post('organizations/{organization}/retry', [PlatformOrganizationController::class, 'retry'])->whereUuid('organization');
            Route::post('organizations/{organization}/restore-demo', [PlatformOrganizationController::class, 'restoreDemo'])->whereUuid('organization');
            Route::post('organizations/{organization}/resend-welcome', [PlatformOrganizationController::class, 'resendWelcome'])->whereUuid('organization')->middleware('throttle:sensitive');
            // 1.39: exclusão definitiva (agendada; o comando apaga quando o prazo vence).
            Route::post('organizations/{organization}/deletion', [PlatformOrganizationController::class, 'scheduleDeletion'])->whereUuid('organization')->middleware('throttle:sensitive');
            Route::delete('organizations/{organization}/deletion', [PlatformOrganizationController::class, 'cancelDeletion'])->whereUuid('organization');
            // 1.40: monitoramento do sistema (tempo real).
            Route::get('monitoring', PlatformMonitoringController::class);
            // 1.38: planos, cobrança e consumo dos clientes.
            Route::get('plans', [PlatformBillingController::class, 'plans']);
            Route::post('plans', [PlatformBillingController::class, 'savePlan']);
            Route::patch('plans/{plan}', [PlatformBillingController::class, 'savePlan'])->whereUuid('plan');
            Route::get('organizations/{organization}/account', [PlatformBillingController::class, 'account'])->whereUuid('organization');
            Route::put('organizations/{organization}/subscription', [PlatformBillingController::class, 'saveSubscription'])->whereUuid('organization');
            Route::post('organizations/{organization}/invoices', [PlatformBillingController::class, 'generateInvoice'])->whereUuid('organization');
            Route::post('invoices/{invoice}/{action}', [PlatformBillingController::class, 'invoiceAction'])->whereUuid('invoice')->whereIn('action', ['pay', 'reopen', 'void']);
            Route::post('organizations/{organization}/demo-owner-password', [PlatformBillingController::class, 'demoOwnerPassword'])->whereUuid('organization')->middleware('throttle:sensitive');
        });
        // 1.37: pedidos da própria pessoa para entrar numa equipe.
        Route::get('me/requests', [MyRequestsController::class, 'index']);
        Route::post('me/join-requests', [MyRequestsController::class, 'join'])->middleware('throttle:sensitive');
        Route::post('me/join-requests/{joinRequest}/cancel', [MyRequestsController::class, 'cancelJoin'])->whereUuid('joinRequest');
        Route::patch('me/preferences', [PreferencesController::class, 'update']);
        Route::post('me/photo', [PhotoController::class, 'store'])->middleware('throttle:sensitive');
        Route::patch('me/photo', [PhotoController::class, 'update']);
        Route::delete('me/photo', [PhotoController::class, 'destroy']);
        Route::post('invitations/{token}/accept', [InvitationResponseController::class, 'acceptByToken'])->middleware(['throttle:invite', ResolveSiteOrganization::class]);
        Route::post('me/invitations/{invitation}/accept', [InvitationResponseController::class, 'accept'])->whereUuid('invitation');
        Route::post('me/invitations/{invitation}/decline', [InvitationResponseController::class, 'decline'])->whereUuid('invitation');

        Route::prefix('organizations/{organization}')
            ->whereUuid('organization')
            ->middleware([EnsurePasswordChanged::class, ResolveOrganization::class])
            ->group(function () {
                Route::get('home', HomeController::class);

                Route::post('demo/restore', [DemoController::class, 'restore'])->middleware('throttle:sensitive');
                Route::get('branding', [BrandingController::class, 'show']);
                Route::patch('branding', [BrandingController::class, 'update']);
                Route::post('branding/preview', [BrandingController::class, 'preview']);
                Route::get('branding/logo', [BrandingController::class, 'logo']);
                Route::post('branding/logo', [BrandingController::class, 'storeLogo'])->middleware('throttle:sensitive');
                Route::delete('branding/logo', [BrandingController::class, 'destroyLogo']);

                Route::get('units', [UnitController::class, 'index']);
                Route::post('units', [UnitController::class, 'store']);
                Route::get('units/{unit}', [UnitController::class, 'show'])->whereUuid('unit');
                Route::patch('units/{unit}', [UnitController::class, 'update'])->whereUuid('unit');

                Route::get('units/{unit}/hours', [UnitHoursController::class, 'show'])->whereUuid('unit');
                Route::put('units/{unit}/hours', [UnitHoursController::class, 'update'])->whereUuid('unit');
                Route::get('units/{unit}/stations', [StationController::class, 'index'])->whereUuid('unit');
                Route::post('units/{unit}/stations', [StationController::class, 'store'])->whereUuid('unit');
                Route::patch('units/{unit}/stations/{station}', [StationController::class, 'update'])->whereUuid(['unit', 'station']);

                Route::get('services', [ServiceController::class, 'index']);
                Route::post('services', [ServiceController::class, 'store']);
                Route::patch('services/{service}', [ServiceController::class, 'update'])->whereUuid('service');
                Route::get('services/{service}/supplies', [ServiceController::class, 'supplies'])->whereUuid('service');
                Route::put('services/{service}/supplies', [ServiceController::class, 'saveSupplies'])->whereUuid('service');
                Route::get('reports/service-margins', [ReportController::class, 'serviceMargins']);
                Route::get('reports/attendance', [ReportController::class, 'attendance']);
                Route::get('reports/overview', [ReportController::class, 'overview']); // 1.36
                Route::put('reports/attendance/target', [ReportController::class, 'waitTarget']);

                Route::get('professionals', [ProfessionalController::class, 'index']);
                Route::post('professionals', [ProfessionalController::class, 'store']);
                Route::get('professionals/{professional}', [ProfessionalController::class, 'show'])->whereUuid('professional');
                Route::patch('professionals/{professional}', [ProfessionalController::class, 'update'])->whereUuid('professional');
                // Vínculos e contratos (1.24c)
                Route::get('contracts', [ContractController::class, 'overview']);
                Route::get('professionals/{professional}/contracts', [ContractController::class, 'index'])->whereUuid('professional');
                Route::post('professionals/{professional}/contracts', [ContractController::class, 'store'])->whereUuid('professional');
                Route::patch('contracts/{contract}', [ContractController::class, 'update'])->whereUuid('contract');
                Route::post('contracts/{contract}/end', [ContractController::class, 'end'])->whereUuid('contract');
                Route::get('professionals/{professional}/schedule', [ProfessionalController::class, 'schedule'])->whereUuid('professional');
                Route::put('professionals/{professional}/schedule', [ProfessionalController::class, 'updateSchedule'])
                    ->whereUuid('professional')->name('professionals.schedule.update');

                Route::get('time-blocks', [TimeBlockController::class, 'index']);
                Route::post('time-blocks', [TimeBlockController::class, 'store']);
                Route::delete('time-blocks/{block}', [TimeBlockController::class, 'destroy'])->whereUuid('block');

                // 1.19: meus horários (o profissional vem do vínculo do acesso) e decisão dos pedidos de folga.
                Route::get('me/schedule', [OwnScheduleController::class, 'show']);
                Route::get('me/day', [ProfessionalSpaceController::class, 'day']); // 1.36
                Route::get('me/professional', [ProfessionalSpaceController::class, 'profile']);
                Route::patch('me/professional', [ProfessionalSpaceController::class, 'updateProfile']);
                Route::post('me/schedule/blocks', [OwnScheduleController::class, 'storeBlock']);
                Route::delete('me/schedule/blocks/{block}', [OwnScheduleController::class, 'destroyBlock'])->whereUuid('block');
                Route::post('me/schedule/close-day', [OwnScheduleController::class, 'closeDay']);
                Route::post('me/schedule/reopen-day', [OwnScheduleController::class, 'reopenDay']);
                Route::post('me/schedule/extra-hours', [OwnScheduleController::class, 'storeExtra']);
                Route::delete('me/schedule/extra-hours/{extra}', [OwnScheduleController::class, 'destroyExtra'])->whereUuid('extra');
                Route::post('me/schedule/time-off', [OwnScheduleController::class, 'requestTimeOff']);
                Route::post('me/schedule/time-off/{timeOff}/cancel', [OwnScheduleController::class, 'cancelTimeOff'])->whereUuid('timeOff');
                Route::get('time-off-requests', [TimeOffRequestController::class, 'index']);
                Route::post('time-off-requests/{timeOff}/approve', [TimeOffRequestController::class, 'approve'])->whereUuid('timeOff');
                Route::post('time-off-requests/{timeOff}/reject', [TimeOffRequestController::class, 'reject'])->whereUuid('timeOff');

                Route::get('agenda', [AgendaController::class, 'day']);
                Route::get('availability', [AgendaController::class, 'availability']);
                Route::post('appointments', [AppointmentController::class, 'store'])->name('appointments.store');
                Route::get('appointments/{appointment}', [AppointmentController::class, 'show'])->whereUuid('appointment');
                Route::post('appointments/{appointment}/reschedule', [AppointmentController::class, 'reschedule'])->whereUuid('appointment');
                Route::post('appointments/{appointment}/cancel', [AppointmentController::class, 'cancel'])->whereUuid('appointment');

                Route::post('appointments/{appointment}/check-in', [AppointmentController::class, 'checkIn'])->whereUuid('appointment');
                Route::post('appointments/{appointment}/no-show', [AppointmentController::class, 'noShow'])->whereUuid('appointment');
                Route::get('appointments/{appointment}/check-in-link', [AppointmentController::class, 'checkInLink'])->whereUuid('appointment');

                Route::post('realtime/auth', [RealtimeController::class, 'auth']);

                Route::get('displays', [DisplayController::class, 'index']);
                Route::post('displays', [DisplayController::class, 'store']);
                Route::patch('displays/{display}', [DisplayController::class, 'update'])->whereUuid('display');
                Route::post('displays/{display}/pairing', [DisplayController::class, 'pairing'])->whereUuid('display')->middleware('throttle:sensitive');
                Route::post('displays/{display}/disconnect', [DisplayController::class, 'disconnect'])->whereUuid('display');
                Route::get('display-promotions', [DisplayPromotionController::class, 'index']);
                Route::post('display-promotions', [DisplayPromotionController::class, 'store']);
                Route::patch('display-promotions/{promotion}', [DisplayPromotionController::class, 'update'])->whereUuid('promotion');
                Route::delete('display-promotions/{promotion}', [DisplayPromotionController::class, 'destroy'])->whereUuid('promotion');
                Route::get('display-promotions/{promotion}/image', [DisplayPromotionController::class, 'image'])->whereUuid('promotion');
                Route::post('display-promotions/{promotion}/image', [DisplayPromotionController::class, 'storeImage'])->whereUuid('promotion')->middleware('throttle:sensitive');
                Route::delete('display-promotions/{promotion}/image', [DisplayPromotionController::class, 'destroyImage'])->whereUuid('promotion');

                Route::get('tabs', [TabController::class, 'index']);
                Route::post('tabs', [TabController::class, 'store']);
                Route::prefix('tabs/{tab}')->whereUuid('tab')->group(function () {
                    Route::get('/', [TabController::class, 'show']);
                    Route::post('items', [TabController::class, 'addItem'])->name('tabs.items.store');
                    Route::patch('items/{item}', [TabController::class, 'updateItem'])->whereUuid('item')->name('tabs.items.update');
                    Route::post('items/{item}/remove', [TabController::class, 'removeItem'])->whereUuid('item')->name('tabs.items.remove');
                    Route::post('items/{item}/adjust', [TabController::class, 'adjustItem'])->whereUuid('item')->name('tabs.items.adjust');
                    Route::post('adjust', [TabController::class, 'adjust'])->name('tabs.adjust');
                    Route::post('close', [TabController::class, 'close'])->name('tabs.close');
                    Route::post('reopen', [TabController::class, 'reopen'])->name('tabs.reopen');
                    Route::post('cancel', [TabController::class, 'cancel'])->name('tabs.cancel');
                    Route::put('fiscal-parties', [TabController::class, 'fiscalParties']);
                    Route::post('payment-preview', [CashController::class, 'preview']);
                    Route::post('pay', [CashController::class, 'pay']);
                    // Cobrança externa (1.33): simulador fora de produção ou conta Mercado Pago do estabelecimento
                    Route::get('checkout', [CheckoutController::class, 'show']);
                    Route::post('checkout', [CheckoutController::class, 'store'])->middleware('throttle:sensitive');
                    Route::post('checkout/link', [CheckoutController::class, 'link'])->middleware('throttle:sensitive');
                    Route::post('refund', [CashController::class, 'refund'])->middleware('throttle:sensitive');
                    Route::get('receipt', [CashController::class, 'receipt']);
                    Route::get('products', [ProductController::class, 'forTab']);
                });

                Route::get('cash', [CashController::class, 'show']);
                Route::post('cash/open', [CashController::class, 'open']);
                Route::get('cash-sessions/{session}', [CashController::class, 'session'])->whereUuid('session');
                Route::post('cash-sessions/{session}/movements', [CashController::class, 'movement'])->whereUuid('session');
                Route::post('cash-sessions/{session}/close', [CashController::class, 'close'])->whereUuid('session');

                Route::get('offline', [OfflineController::class, 'show']);
                Route::put('offline/pin', [OfflineController::class, 'pin'])->middleware('throttle:sensitive');
                Route::post('offline/devices', [OfflineController::class, 'register']);
                Route::post('offline/devices/{device}/revoke', [OfflineController::class, 'revoke'])->whereUuid('device');
                Route::post('offline/devices/{device}/grant', [OfflineController::class, 'grant'])->whereUuid('device');
                Route::post('offline/devices/{device}/sync', [OfflineController::class, 'sync'])->whereUuid('device')->name('offline.sync');
                Route::post('offline/events/{event}/resolve', [OfflineController::class, 'resolve'])->whereUuid('event');

                Route::get('products', [ProductController::class, 'index']);
                Route::post('products', [ProductController::class, 'store']);
                Route::get('product-categories', [ProductController::class, 'categories']);
                Route::post('product-categories', [ProductController::class, 'storeCategory']);
                Route::patch('product-categories/{category}', [ProductController::class, 'updateCategory'])->whereUuid('category');
                Route::get('products/pricing', [ProductController::class, 'pricing']);
                Route::patch('products/pricing', [ProductController::class, 'updatePricing']);
                Route::post('products/price-suggestion', [ProductController::class, 'suggestion']);
                Route::post('products/reprice/preview', [ProductController::class, 'repricePreview']);
                Route::post('products/reprice', [ProductController::class, 'reprice']);
                Route::get('products/{product}', [ProductController::class, 'show'])->whereUuid('product');
                Route::patch('products/{product}', [ProductController::class, 'update'])->whereUuid('product');
                Route::post('products/{product}/stock', [ProductController::class, 'stock'])->whereUuid('product');
                Route::post('products/receive', [ProductController::class, 'receive']); // 1.34: mercadoria da nota de compra
                Route::put('products/{product}/minimum', [ProductController::class, 'minimum'])->whereUuid('product');

                Route::get('commissions', [CommissionController::class, 'statement']);
                Route::get('commission-payouts', [PayoutController::class, 'index']);
                Route::get('commission-payouts/preview', [PayoutController::class, 'preview']);
                Route::post('commission-payouts', [PayoutController::class, 'store']);
                Route::get('commission-payouts/{payout}', [PayoutController::class, 'show'])->whereUuid('payout');
                Route::get('commission-payouts/{payout}/pdf', [PayoutController::class, 'pdf'])->whereUuid('payout');
                Route::post('commission-payouts/{payout}/cancel', [PayoutController::class, 'cancel'])->whereUuid('payout');
                Route::post('commission-payouts/{payout}/sign', [PayoutController::class, 'sign'])->whereUuid('payout');
                Route::post('commission-payouts/{payout}/dispute', [PayoutController::class, 'dispute'])->whereUuid('payout');
                Route::get('my-earnings', [PayoutController::class, 'earnings']);
                Route::get('adjustments', [AdjustmentController::class, 'index']);
                Route::post('adjustments', [AdjustmentController::class, 'store']);
                Route::post('adjustments/{adjustment}/cancel', [AdjustmentController::class, 'cancel'])->whereUuid('adjustment');
                // Financeiro (1.23): contas a pagar e gastos fixos
                Route::get('finance/bills', [FinanceBillController::class, 'index']);
                Route::post('finance/bills', [FinanceBillController::class, 'store']);
                Route::get('finance/bills/{bill}', [FinanceBillController::class, 'show'])->whereUuid('bill');
                Route::patch('finance/bills/{bill}', [FinanceBillController::class, 'update'])->whereUuid('bill');
                Route::post('finance/bills/{bill}/pay', [FinanceBillController::class, 'pay'])->whereUuid('bill');
                Route::post('finance/bills/{bill}/unpay', [FinanceBillController::class, 'unpay'])->whereUuid('bill');
                Route::post('finance/bills/{bill}/cancel', [FinanceBillController::class, 'cancel'])->whereUuid('bill');
                Route::get('finance/recurring', [FinanceRecurringController::class, 'index']);
                Route::post('finance/recurring', [FinanceRecurringController::class, 'store']);
                Route::patch('finance/recurring/{recurring}', [FinanceRecurringController::class, 'update'])->whereUuid('recurring');
                // Encerramento mensal (1.29)
                Route::get('finance/closings', [ClosingController::class, 'index']);
                Route::get('finance/closings/show', [ClosingController::class, 'show']);
                Route::get('accounting/overview', [ClosingController::class, 'overview']);
                // NFS-e Nacional (1.32a): rascunhos validados no XSD, sem transmissão
                Route::get('fiscal/nfse', [NfseController::class, 'show']);
                Route::put('fiscal/nfse/profile', [NfseController::class, 'saveProfile']);
                Route::post('fiscal/nfse/documents', [NfseController::class, 'prepare'])->middleware('throttle:documents');
                Route::get('fiscal/nfse/documents/{document}/xml', [NfseController::class, 'xml'])->whereUuid('document');
                Route::post('fiscal/nfse/documents/{document}/discard', [NfseController::class, 'discard'])->whereUuid('document');
                Route::post('fiscal/nfse/documents/{document}/transmit', [NfseController::class, 'transmit'])->whereUuid('document')->middleware('throttle:documents');
                Route::post('fiscal/nfse/documents/{document}/refresh', [NfseController::class, 'refresh'])->whereUuid('document')->middleware('throttle:documents');
                Route::post('fiscal/nfse/documents/{document}/cancel', [NfseController::class, 'cancel'])->whereUuid('document')->middleware('throttle:documents');
                Route::post('fiscal/nfse/documents/{document}/replace', [NfseController::class, 'replace'])->whereUuid('document')->middleware('throttle:documents');
                Route::get('fiscal/nfse/documents/{document}/authorized-xml', [NfseController::class, 'authorizedXml'])->whereUuid('document');
                Route::get('fiscal/nfse/documents/{document}/danfse', [NfseController::class, 'danfse'])->whereUuid('document')->middleware('throttle:documents');
                Route::post('fiscal/nfse/certificate', [NfseController::class, 'uploadCertificate'])->middleware('throttle:documents');
                Route::post('fiscal/nfse/certificate/{certificate}/revoke', [NfseController::class, 'revokeCertificate'])->whereUuid('certificate');
                Route::post('fiscal/nfse/distribution/sync', [NfseController::class, 'syncDistribution'])->middleware('throttle:documents');
                Route::get('fiscal/nfse/agreement', [NfseController::class, 'agreement'])->middleware('throttle:documents');
                Route::post('checkout-attempts/{attempt}/refresh', [CheckoutController::class, 'refresh'])->whereUuid('attempt');
                Route::post('checkout-attempts/{attempt}/cancel', [CheckoutController::class, 'cancel'])->whereUuid('attempt');
                Route::post('checkout-attempts/{attempt}/simulate', [CheckoutController::class, 'simulate'])->whereUuid('attempt');
                // Integração com a operadora (1.33b): conta do estabelecimento, maquininhas, caixas
                Route::get('payment-integrations/mercadopago', [PaymentIntegrationController::class, 'show']);
                Route::middleware('throttle:sensitive')->group(function () {
                    Route::post('payment-integrations/mercadopago/connect', [PaymentIntegrationController::class, 'connect']);
                    Route::post('payment-integrations/mercadopago/callback', [PaymentIntegrationController::class, 'callback']);
                    Route::post('payment-integrations/mercadopago/disconnect', [PaymentIntegrationController::class, 'disconnect']);
                    Route::post('payment-integrations/mercadopago/terminals/sync', [PaymentIntegrationController::class, 'syncTerminals']);
                    Route::put('payment-integrations/mercadopago/terminals/{terminal}', [PaymentIntegrationController::class, 'bindTerminal'])->whereUuid('terminal');
                    Route::post('payment-integrations/mercadopago/units/{unit}', [PaymentIntegrationController::class, 'bindUnit'])->whereUuid('unit');
                });
                // Pacote do contador (1.31)
                Route::get('accounting/exports', [AccountingExportController::class, 'index']);
                Route::post('accounting/exports', [AccountingExportController::class, 'store'])->middleware('throttle:documents');
                Route::get('accounting/exports/{export}/download', [AccountingExportController::class, 'download'])->whereUuid('export')
                    ->middleware(['signed:relative', 'throttle:documents'])->name('accounting.exports.download');
                Route::get('finance/closings/versions/{version}', [ClosingController::class, 'version'])->whereUuid('version')->middleware('throttle:documents');
                Route::post('finance/closings/{action}', [ClosingController::class, 'transition'])->where('action', '[a-z_]+');
                // Conciliação (1.28)
                Route::get('finance/reconciliation', [ReconciliationController::class, 'index']);
                Route::post('finance/reconciliation/imports', [ReconciliationController::class, 'import'])->middleware('throttle:documents');
                Route::post('finance/reconciliation/imports/{import}/confirm', [ReconciliationController::class, 'confirm']);
                Route::post('finance/reconciliation/imports/{import}/cancel', [ReconciliationController::class, 'cancel']);
                Route::post('finance/reconciliation/matches', [ReconciliationController::class, 'match']);
                Route::post('finance/reconciliation/matches/{match}/undo', [ReconciliationController::class, 'undo']);
                Route::post('finance/reconciliation/lines/{line}/ignore', [ReconciliationController::class, 'ignore']);
                Route::post('finance/reconciliation/lines/{line}/restore', [ReconciliationController::class, 'restore']);
                // Comprovantes e documentos (1.27)
                Route::get('documents', [DocumentController::class, 'index']);
                Route::post('documents', [DocumentController::class, 'store'])->middleware('throttle:documents');
                Route::get('documents/{document}/download', [DocumentController::class, 'download'])->middleware('throttle:documents');
                Route::post('documents/{document}/discard', [DocumentController::class, 'discard']);
                // Painel do dono, DRE, fluxo de caixa e indicadores (1.25)
                Route::get('finance/dashboard', [FinanceReportController::class, 'dashboard']);
                Route::get('finance/dre', [FinanceReportController::class, 'dre']);
                Route::get('finance/dre.pdf', [FinanceReportController::class, 'drePdf'])->middleware('throttle:sensitive');
                Route::get('finance/dre.csv', [FinanceReportController::class, 'dreCsv'])->middleware('throttle:sensitive');
                Route::get('finance/cash-flow', [FinanceReportController::class, 'cashFlow']);
                Route::get('finance/indicators', [FinanceReportController::class, 'indicators']);
                // Contas a receber (1.24)
                Route::get('finance/receivables', [ReceivableController::class, 'index']);
                Route::post('finance/receivables', [ReceivableController::class, 'store']);
                Route::post('finance/receivables/receive', [ReceivableController::class, 'receiveMany']);
                Route::post('finance/receivables/{receivable}/receive', [ReceivableController::class, 'receive'])->whereUuid('receivable');
                Route::post('finance/receivables/{receivable}/unreceive', [ReceivableController::class, 'unreceive'])->whereUuid('receivable');
                Route::post('finance/receivables/{receivable}/cancel', [ReceivableController::class, 'cancel'])->whereUuid('receivable');
                Route::post('finance/receivables/{receivable}/receive-at-cash', [ReceivableController::class, 'receiveAtCash'])->whereUuid('receivable');
                // Registro financeiro (1.24b, ADR-0010)
                Route::get('finance/ledger', [LedgerController::class, 'index']);
                Route::post('finance/ledger', [LedgerController::class, 'store']);
                Route::post('finance/ledger/transfer', [LedgerController::class, 'transfer']);
                Route::post('finance/ledger/{entry}/reverse', [LedgerController::class, 'reverse'])->whereUuid('entry');
                Route::get('finance/setup', [LedgerController::class, 'setup']);
                Route::post('finance/chart-accounts', [LedgerController::class, 'storeChartAccount']);
                Route::patch('finance/chart-accounts/{account}', [LedgerController::class, 'updateChartAccount'])->whereUuid('account');
                Route::post('finance/cost-centers', [LedgerController::class, 'saveCostCenter']);
                Route::patch('finance/cost-centers/{center}', [LedgerController::class, 'saveCostCenter'])->whereUuid('center');
                Route::post('finance/financial-accounts', [LedgerController::class, 'saveFinancialAccount']);
                Route::patch('finance/financial-accounts/{account}', [LedgerController::class, 'saveFinancialAccount'])->whereUuid('account');
                Route::put('finance/payment-methods/{method}/account', [LedgerController::class, 'mapPaymentMethod'])->whereUuid('method');
                Route::get('consumptions', [ConsumptionController::class, 'index']);
                Route::get('consumptions/products', [ConsumptionController::class, 'products']);
                Route::post('consumptions', [ConsumptionController::class, 'store']);
                Route::post('consumptions/{consumption}/cancel', [ConsumptionController::class, 'cancel'])->whereUuid('consumption');
                Route::get('commission-rules', [CommissionController::class, 'rules']);
                Route::post('commission-rules', [CommissionController::class, 'store']);
                Route::post('commission-rules/{rule}/end', [CommissionController::class, 'end'])->whereUuid('rule');
                Route::delete('commission-rules/{rule}', [CommissionController::class, 'destroy'])->whereUuid('rule');

                Route::get('units/{unit}/payment-methods', [PaymentMethodController::class, 'index'])->whereUuid('unit');
                Route::post('units/{unit}/payment-methods', [PaymentMethodController::class, 'store'])->whereUuid('unit');
                Route::patch('units/{unit}/payment-methods/{method}', [PaymentMethodController::class, 'update'])->whereUuid(['unit', 'method']);

                Route::get('queue', [QueueController::class, 'show']);
                Route::post('queue/call-next', [QueueController::class, 'callNext']);
                Route::post('queue/close', [QueueController::class, 'close']);
                Route::post('queue/reopen', [QueueController::class, 'reopen']);
                Route::get('queue/preview', [QueueController::class, 'preview']);
                Route::get('queue/day-station', [QueueController::class, 'dayStation']);
                Route::put('queue/day-station', [QueueController::class, 'setDayStation']);
                Route::post('visits', [QueueController::class, 'walkIn']);
                Route::post('visits/{visit}/transition', [QueueController::class, 'transition'])->whereUuid('visit');
                Route::post('visits/{visit}/reassign', [QueueController::class, 'reassign'])->whereUuid('visit');

                Route::get('clients', [ClientController::class, 'index']);
                Route::post('clients', [ClientController::class, 'store']);
                Route::get('clients/{client}', [ClientController::class, 'show'])->whereUuid('client');
                Route::patch('clients/{client}', [ClientController::class, 'update'])->whereUuid('client');
                Route::get('clients/{client}/photo', [ClientController::class, 'photo'])->whereUuid('client');
                Route::post('clients/{client}/photo', [ClientController::class, 'storePhoto'])->whereUuid('client')->middleware('throttle:sensitive');
                Route::delete('clients/{client}/photo', [ClientController::class, 'destroyPhoto'])->whereUuid('client');

                // Cadastro fiscal e contrapartes (1.24a)
                Route::get('counterparties', [CounterpartyController::class, 'index']);
                Route::post('counterparties', [CounterpartyController::class, 'store']);
                Route::get('counterparties/{counterparty}', [CounterpartyController::class, 'show'])->whereUuid('counterparty');
                Route::patch('counterparties/{counterparty}', [CounterpartyController::class, 'update'])->whereUuid('counterparty');
                Route::post('counterparties/{counterparty}/reveal', [CounterpartyController::class, 'reveal'])->whereUuid('counterparty')->middleware('throttle:sensitive');
                Route::get('fiscal-entities', [FiscalEntityController::class, 'index']);
                Route::post('fiscal-entities', [FiscalEntityController::class, 'store']);
                Route::patch('fiscal-entities/{entity}', [FiscalEntityController::class, 'update'])->whereUuid('entity');

                Route::get('roles', [RoleController::class, 'index']);

                Route::get('members', [MemberController::class, 'index']);
                Route::get('invitations', [InvitationController::class, 'index']);
                Route::get('join-requests', [JoinRequestController::class, 'index']);
                Route::post('join-requests/{joinRequest}/accept', [JoinRequestController::class, 'accept'])->whereUuid('joinRequest');
                Route::post('join-requests/{joinRequest}/reject', [JoinRequestController::class, 'reject'])->whereUuid('joinRequest');
                Route::post('invitations', [InvitationController::class, 'store'])->middleware('throttle:sensitive');
                Route::post('invitations/{invitation}/resend', [InvitationController::class, 'resend'])->whereUuid('invitation')->middleware('throttle:sensitive');
                Route::post('invitations/{invitation}/revoke', [InvitationController::class, 'revoke'])->whereUuid('invitation');
                Route::get('members/{member}', [MemberController::class, 'show'])->whereUuid('member');
                Route::patch('members/{member}', [MemberController::class, 'update'])->whereUuid('member');

                Route::get('audit-logs', [AuditLogController::class, 'index']);
            });
    });
});
