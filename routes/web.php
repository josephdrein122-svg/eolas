<?php

use App\Http\Controllers\AddressLookupController;
use App\Http\Controllers\AggregatorQuoteController;
use App\Http\Controllers\AiConfigurationController;
use App\Http\Controllers\AiConversationController;
use App\Http\Controllers\AiHubController;
use App\Http\Controllers\ApprovedLoginLocationController;
use App\Http\Controllers\Auth\LoginController;
use App\Http\Controllers\Auth\MfaController;
use App\Http\Controllers\Auth\NewPasswordController;
use App\Http\Controllers\AutomationController;
use App\Http\Controllers\BrandController;
use App\Http\Controllers\BrandSwitchController;
use App\Http\Controllers\BrokerReferralController;
use App\Http\Controllers\ClaimController;
use App\Http\Controllers\CoachFeedbackController;
use App\Http\Controllers\CommandCentreController;
use App\Http\Controllers\CommercialInsuranceController;
use App\Http\Controllers\CommercialRuleController;
use App\Http\Controllers\CommunicationController;
use App\Http\Controllers\CoverComparisonController;
use App\Http\Controllers\CoverReviewController;
use App\Http\Controllers\CustomerAddressController;
use App\Http\Controllers\CustomerController;
use App\Http\Controllers\CustomerNoteController;
use App\Http\Controllers\CustomerPortalController;
use App\Http\Controllers\CustomerRelationshipController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\DiscountApprovalController;
use App\Http\Controllers\DocumentController;
use App\Http\Controllers\EmailIntelligenceController;
use App\Http\Controllers\ESignPackController;
use App\Http\Controllers\ESignReviewController;
use App\Http\Controllers\ExternalMarketQuoteController;
use App\Http\Controllers\FileNoteController;
use App\Http\Controllers\FinanceController;
use App\Http\Controllers\HostedQuotesController;
use App\Http\Controllers\IngestionEventController;
use App\Http\Controllers\InsurancePolicyController;
use App\Http\Controllers\InsurerAgreementController;
use App\Http\Controllers\InsurerDocumentController;
use App\Http\Controllers\InsurerInstructionController;
use App\Http\Controllers\InsurerMatrixController;
use App\Http\Controllers\InsurerShortlistController;
use App\Http\Controllers\IntegrationController;
use App\Http\Controllers\IntelligenceController;
use App\Http\Controllers\InternalQuoteController;
use App\Http\Controllers\IonadAccessCodeController;
use App\Http\Controllers\IonadExtensionConnectController;
use App\Http\Controllers\IonadExtensionTokenController;
use App\Http\Controllers\MicrosoftMailboxController;
use App\Http\Controllers\NotificationController;
use App\Http\Controllers\NvtPrivateCarProbeController;
use App\Http\Controllers\OpenGiInterchangeController;
use App\Http\Controllers\OpenGiProspectTestController;
use App\Http\Controllers\OpenGiQuoteDiagnosticController;
use App\Http\Controllers\PricingRuleController;
use App\Http\Controllers\PricingStudioController;
use App\Http\Controllers\PrivateCarMarketController;
use App\Http\Controllers\PrivateCarQuoteController;
use App\Http\Controllers\PrivateCarVehicleController;
use App\Http\Controllers\ProductControlController;
use App\Http\Controllers\ProductController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\PublicQuoteController;
use App\Http\Controllers\QuotationController;
use App\Http\Controllers\QuoteBuyAdminController;
use App\Http\Controllers\QuoteRecoveryController;
use App\Http\Controllers\RenewalController;
use App\Http\Controllers\ReportController;
use App\Http\Controllers\RevenueIntelligenceController;
use App\Http\Controllers\SalesCoachController;
use App\Http\Controllers\SalesControlController;
use App\Http\Controllers\SearchController;
use App\Http\Controllers\SecurityDashboardController;
use App\Http\Controllers\SettingsController;
use App\Http\Controllers\TaskController;
use App\Http\Controllers\TaxiLookupController;
use App\Http\Controllers\UnderwriterDirectoryController;
use App\Http\Controllers\UnderwriterSubmissionController;
use App\Http\Controllers\UserController;
use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return auth()->check()
        ? redirect()->route('dashboard')
        : redirect()->route('login');
});

Route::middleware('guest')->group(function () {
    Route::get('/login', [LoginController::class, 'create'])->name('login');
    Route::post('/login', [LoginController::class, 'store'])->middleware('throttle:login');
    Route::get('/two-factor-challenge', [MfaController::class, 'create'])->name('mfa.challenge');
    Route::post('/two-factor-challenge', [MfaController::class, 'store'])->middleware('throttle:mfa');
    Route::get('/forgot-password', [NewPasswordController::class, 'create'])->name('password.request');
    Route::post('/forgot-password', [NewPasswordController::class, 'store'])->middleware('throttle:login')->name('password.email');
    Route::get('/reset-password/{token}', [NewPasswordController::class, 'edit'])->name('password.reset');
    Route::post('/reset-password', [NewPasswordController::class, 'update'])->name('password.update');
});

Route::post('/logout', [LoginController::class, 'destroy'])->middleware('auth')->name('logout');

Route::middleware('throttle:esign')->group(function () {
    Route::get('/sign/acceptance', [ESignReviewController::class, 'acceptance'])->name('esign.acceptance');
    Route::get('/sign/{token}', [ESignReviewController::class, 'show'])->where('token', '[A-Za-z0-9]{40,80}')->name('esign.review');
    Route::post('/sign/{token}/verify', [ESignReviewController::class, 'verify'])->where('token', '[A-Za-z0-9]{40,80}')->name('esign.verify');
    Route::get('/sign/{token}/documents/{document}', [ESignReviewController::class, 'document'])->where('token', '[A-Za-z0-9]{40,80}')->name('esign.document');
    Route::post('/sign/{token}/correction', [ESignReviewController::class, 'correction'])->where('token', '[A-Za-z0-9]{40,80}')->name('esign.correction');
    Route::post('/sign/{token}', [ESignReviewController::class, 'sign'])->where('token', '[A-Za-z0-9]{40,80}')->name('esign.sign');
});

Route::middleware('throttle:address')->group(function () {
    Route::post('/addresses/suggestions', [AddressLookupController::class, 'suggestions'])->name('addresses.suggestions');
    Route::post('/addresses/retrieve', [AddressLookupController::class, 'retrieve'])->name('addresses.retrieve');
});

Route::middleware('throttle:quote')->group(function () {
    Route::get('/quote', [PublicQuoteController::class, 'home'])->name('quote.home');
    Route::get('/quote/riviera/private-car', [PublicQuoteController::class, 'rivieraShow'])->name('quote.riviera.private-car');
    Route::post('/quote/riviera/private-car', [PublicQuoteController::class, 'rivieraStore'])->name('quote.riviera.private-car.store');
    Route::get('/quote/all-sport', [PublicQuoteController::class, 'allSportHome'])->name('quote.all-sport.home');
    Route::get('/quote/all-sport/private-car', [PublicQuoteController::class, 'allSportShow'])->name('quote.all-sport.private-car');
    Route::post('/quote/all-sport/private-car', [PublicQuoteController::class, 'allSportStore'])->name('quote.all-sport.private-car.store');
    Route::get('/quote/got-2-insure', [PublicQuoteController::class, 'got2Home'])->name('quote.g2i.home');
    Route::get('/quote/got-2-insure/private-car', [PublicQuoteController::class, 'got2Show'])->name('quote.g2i.private-car');
    Route::post('/quote/got-2-insure/private-car', [PublicQuoteController::class, 'got2Store'])->name('quote.g2i.private-car.store');
    Route::get('/quote/resume/{token}', [PublicQuoteController::class, 'resume'])->name('quote.resume');
    Route::post('/quote/resume/{token}/stage', [PublicQuoteController::class, 'move'])->name('quote.resume.move');
    Route::post('/quote/resume/{token}', [PublicQuoteController::class, 'update'])->name('quote.resume.update');
    Route::post('/quote/taxi/vehicle-lookup', [TaxiLookupController::class, 'vehicle'])->name('quote.taxi.vehicle');
    Route::post('/quote/private-car/vehicle-lookup', [PrivateCarVehicleController::class, 'registration'])->name('quote.private-car.vehicle');
    Route::post('/quote/{journey}/private-car/vehicle-lookup', [PrivateCarVehicleController::class, 'publicRegistration'])->name('quote.private-car.vehicle.brand');
    Route::post('/quote/taxi/licensing-authorities', [TaxiLookupController::class, 'licensing'])->name('quote.taxi.licensing');
    Route::post('/quote/taxi/enumerations/{type}', [TaxiLookupController::class, 'enumeration'])->name('quote.taxi.enumeration');
    Route::get('/quote/{product}', [PublicQuoteController::class, 'show'])->name('quote.product');
    Route::post('/quote/{product}', [PublicQuoteController::class, 'store'])->name('quote.product.store');
});

Route::get('/my-account/login', [CustomerPortalController::class, 'login'])->name('portal.login');
Route::post('/my-account/login', [CustomerPortalController::class, 'authenticate'])->middleware('throttle:portal')->name('portal.login.store');
Route::post('/my-account/logout', [CustomerPortalController::class, 'logout'])->name('portal.logout');
Route::middleware('portal')->group(function () {
    Route::get('/my-account', [CustomerPortalController::class, 'home'])->name('portal.home');
    Route::post('/my-account/address', [CustomerPortalController::class, 'updateAddress'])->name('portal.address');
    Route::get('/my-account/policies', [CustomerPortalController::class, 'policies'])->name('portal.policies');
    Route::get('/my-account/documents', [CustomerPortalController::class, 'documents'])->name('portal.documents');
    Route::get('/my-account/documents/{document}', [CustomerPortalController::class, 'download'])->name('portal.documents.download');
    Route::get('/my-account/support', [CustomerPortalController::class, 'support'])->name('portal.support');
});

Route::post('/integrations/events/{provider}', [IngestionEventController::class, 'store'])
    ->middleware('throttle:ingest')
    ->name('integrations.events.store');

Route::middleware(['auth', 'mfa', 'brand', 'location'])->group(function () {
    Route::get('/dashboard', [DashboardController::class, 'index'])->name('dashboard');
    Route::get('/dashboard/shelves/{shelf}', [DashboardController::class, 'shelf'])->name('dashboard.shelf');
    Route::get('/search', [SearchController::class, 'index'])->name('search');
    Route::post('/active-brand', [BrandSwitchController::class, 'update'])->name('brand.switch');

    Route::get('/notifications', [NotificationController::class, 'index'])->name('notifications.index');
    Route::post('/notifications/read-all', [NotificationController::class, 'readAll'])->name('notifications.read-all');
    Route::post('/notifications/{notification}/read', [NotificationController::class, 'read'])->name('notifications.read');
    Route::get('/notifications/{notification}/open', [NotificationController::class, 'open'])->name('notifications.open');

    Route::get('/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::put('/profile/password', [ProfileController::class, 'updatePassword'])->name('profile.password');
    Route::get('/profile/two-factor', [MfaController::class, 'edit'])->name('mfa.setup');
    Route::post('/profile/two-factor', [MfaController::class, 'confirm'])->name('mfa.confirm');
    Route::delete('/profile/two-factor', [MfaController::class, 'destroy'])->name('mfa.disable');

    Route::middleware('permission:customers.create')->group(function () {
        Route::get('/customers/create', [CustomerController::class, 'create'])->name('customers.create');
        Route::post('/customers', [CustomerController::class, 'store'])->name('customers.store');
    });

    Route::middleware('permission:customers.view')->group(function () {
        Route::get('/customers', [CustomerController::class, 'index'])->name('customers.index');
        Route::post('/customers/open-gi-lookup', [CustomerController::class, 'openGiLookup'])
            ->middleware('throttle:6,1')
            ->name('customers.open-gi-lookup');
        Route::post('/customers/open-gi-quote', [CustomerController::class, 'openGiQuote'])
            ->middleware(['permission:customers.create', 'permission:quotes.create', 'throttle:6,1'])
            ->name('customers.open-gi-quote');
        Route::get('/customers/{customer}', [CustomerController::class, 'show'])->name('customers.show');
    });

    Route::middleware('permission:customers.update')->group(function () {
        Route::get('/customers/{customer}/edit', [CustomerController::class, 'edit'])->name('customers.edit');
        Route::put('/customers/{customer}', [CustomerController::class, 'update'])->name('customers.update');
        Route::post('/customers/{customer}/addresses', [CustomerAddressController::class, 'store'])->name('customers.addresses.store');
        Route::post('/customers/{customer}/notes', [CustomerNoteController::class, 'store'])->name('customers.notes.store');
        Route::post('/customers/{customer}/relationships', [CustomerRelationshipController::class, 'store'])->name('customers.relationships.store');
        Route::post('/customers/{customer}/vehicles', [CustomerController::class, 'storeVehicle'])->name('customers.vehicles.store');
        Route::post('/customers/{customer}/properties', [CustomerController::class, 'storeProperty'])->name('customers.properties.store');
    });

    Route::middleware('permission:quotes.create')->group(function () {
        Route::get('/quotations/aggregator/taxi', [AggregatorQuoteController::class, 'create'])->name('quotations.aggregator');
        Route::post('/quotations/aggregator/taxi', [AggregatorQuoteController::class, 'store'])->name('quotations.aggregator.store');
        Route::get('/quotations/create', [QuotationController::class, 'create'])->name('quotations.create');
        Route::get('/quotations/new', [InternalQuoteController::class, 'create'])->name('quotations.new');
        Route::get('/quotations/customer-search', [InternalQuoteController::class, 'customers'])->name('quotations.customers.search');
        Route::post('/quotations/new', [InternalQuoteController::class, 'store'])->name('quotations.new.store');
        Route::post('/quotations', [QuotationController::class, 'store'])->name('quotations.store');
    });
    Route::middleware('permission:quotes.view')->group(function () {
        Route::get('/quotations', [QuotationController::class, 'index'])->name('quotations.index');
        Route::get('/quotations/intervention', [PrivateCarQuoteController::class, 'queue'])->name('quotations.intervention');
        Route::get('/quote-buy', [QuoteBuyAdminController::class, 'index'])->name('quote-buy.index');
        Route::get('/quotations/{quotation}/panels/{panel}', [InternalQuoteController::class, 'panel'])->name('quotations.panel');
        Route::get('/quotations/{quotation}', [QuotationController::class, 'show'])->name('quotations.show');
        Route::post('/quotations/{quotation}/notes', [FileNoteController::class, 'storeForQuotation'])->name('quotations.notes.store');
        Route::post('/quotations/{quotation}/ionad-code', [IonadAccessCodeController::class, 'store'])->middleware('throttle:ionad-code')->name('quotations.ionad-code.store');
        Route::delete('/quotations/{quotation}/ionad-code', [IonadAccessCodeController::class, 'destroy'])->name('quotations.ionad-code.revoke');
        Route::get('/integrations/ionad/connect', [IonadExtensionConnectController::class, 'show'])->name('ionad.connect');
        Route::post('/integrations/ionad/token', [IonadExtensionTokenController::class, 'store'])->name('ionad.token');
        Route::delete('/integrations/ionad/token', [IonadExtensionTokenController::class, 'destroy'])->name('ionad.token.revoke');
        Route::put('/quotations/{quotation}/answers', [QuotationController::class, 'updateAnswers'])->name('quotations.answers.update');
        Route::put('/quotations/{quotation}/payment-terms', [QuotationController::class, 'updatePaymentTerms'])->name('quotations.payment-terms');
        Route::post('/quotations/{quotation}/simulated-payment', [QuotationController::class, 'simulatePayment'])->name('quotations.simulated-payment');
        Route::put('/quotations/{quotation}/private-car', [PrivateCarQuoteController::class, 'update'])->name('quotations.private-car.update');
        Route::put('/quotations/{quotation}/agent', [InternalQuoteController::class, 'update'])->name('quotations.agent.update');
        Route::post('/quotations/{quotation}/shortlist/{item}', [InsurerShortlistController::class, 'move'])->name('quotations.shortlist.move');
        Route::post('/quotations/{quotation}/shortlist/{item}/draft', [InsurerShortlistController::class, 'saveDraft'])->name('quotations.shortlist.draft');
        Route::post('/quotations/{quotation}/shortlist/{item}/draft/reset', [InsurerShortlistController::class, 'resetDraft'])->name('quotations.shortlist.draft.reset');
        Route::post('/quotations/{quotation}/shortlist/{item}/draft/refresh', [InsurerShortlistController::class, 'refreshDraft'])->name('quotations.shortlist.draft.refresh');
        Route::post('/quotations/{quotation}/shortlist/{item}/draft/open', [InsurerShortlistController::class, 'openDraft'])->name('quotations.shortlist.draft.open');
        Route::post('/quotations/{quotation}/shortlist/{item}/draft/send', [InsurerShortlistController::class, 'sendDraft'])->name('quotations.shortlist.draft.send');
        Route::post('/quotations/{quotation}/insurer-documents', [PrivateCarQuoteController::class, 'storeInsurerDocuments'])->name('quotations.insurer-documents.store');
        Route::post('/quotations/{quotation}/insurer-confirmation', [ESignPackController::class, 'confirmQuote'])->name('quotations.insurer-confirmation.store');
        Route::get('/quotations/{quotation}/esign', [ESignPackController::class, 'show'])->name('quotations.esign.show');
        Route::post('/quotations/{quotation}/esign', [ESignPackController::class, 'store'])->name('quotations.esign.store');
        Route::post('/quotations/{quotation}/esign/request', [ESignPackController::class, 'request'])->name('quotations.esign.request');
        Route::post('/quotations/{quotation}/esign/{pack}/link', [ESignPackController::class, 'link'])->name('quotations.esign.link');
        Route::post('/quotations/{quotation}/esign/{pack}/send', [ESignPackController::class, 'send'])->name('quotations.esign.send');
        Route::post('/quotations/{quotation}/esign/{pack}/revoke', [ESignPackController::class, 'revoke'])->name('quotations.esign.revoke');
        Route::post('/quotations/{quotation}/esign/{pack}/resend', [ESignPackController::class, 'resend'])->name('quotations.esign.resend');
        Route::put('/quotations/{quotation}/customer', [InternalQuoteController::class, 'updateCustomer'])->name('quotations.agent.customer');
        Route::post('/quotations/{quotation}/rate', [InternalQuoteController::class, 'rate'])->name('quotations.agent.rate');
        Route::post('/quotations/{quotation}/motor-authorisation', [InternalQuoteController::class, 'authoriseMotorQuote'])->name('quotations.agent.motor-authorise');
        Route::post('/quotations/{quotation}/motor-synthetic', [InternalQuoteController::class, 'markMotorSynthetic'])->name('quotations.agent.motor-synthetic');
        Route::post('/quotations/{quotation}/motor-quote', [InternalQuoteController::class, 'motorQuote'])->middleware('throttle:motor-uat')->name('quotations.agent.motor-quote');
        Route::post('/quotations/{quotation}/nvt-test-preset', [InternalQuoteController::class, 'nvtTestPreset'])->name('quotations.agent.nvt-test-preset');
        Route::post('/quotations/{quotation}/vehicle-specification', [InternalQuoteController::class, 'confirmVehicleSpecification'])->name('quotations.agent.vehicle-specification');
        Route::post('/quotations/{quotation}/private-car-vehicle', [PrivateCarVehicleController::class, 'search'])->middleware('throttle:motor-catalogue')->name('quotations.agent.private-car-vehicle');
        Route::post('/quotations/{quotation}/vehicle-models', [InternalQuoteController::class, 'retrieveVehicleModels'])->middleware('throttle:motor-catalogue')->name('quotations.agent.vehicle-models');
        Route::post('/quotations/{quotation}/vehicle-specs', [InternalQuoteController::class, 'retrieveVehicleSpecifications'])->middleware('throttle:motor-catalogue')->name('quotations.agent.vehicle-specs');
        Route::get('/quotations/{quotation}/open-gi-diagnostic/{attempt}', OpenGiQuoteDiagnosticController::class)->name('quotations.agent.open-gi-diagnostic');
        Route::post('/quotations/{quotation}/fixtures', [InternalQuoteController::class, 'fixtures'])->name('quotations.agent.fixtures');
        Route::post('/quotations/{quotation}/continuation', [PrivateCarQuoteController::class, 'continuation'])->name('quotations.continuation');
        Route::post('/quotations/{quotation}/private-car/prices', [PrivateCarQuoteController::class, 'enquire'])->name('quotations.private-car.enquire');
        Route::post('/quotations/{quotation}/market/aggregator', [PrivateCarMarketController::class, 'aggregator'])->name('quotations.market.aggregator');
        Route::post('/quotations/{quotation}/market/rating', [PrivateCarMarketController::class, 'rating'])->name('quotations.market.rating');
        Route::post('/quotations/{quotation}/market/transfer', [PrivateCarMarketController::class, 'transfer'])->name('quotations.market.transfer');
        Route::post('/quotations/{quotation}/market/exception', [PrivateCarMarketController::class, 'exception'])->name('quotations.market.exception');
        Route::post('/quotations/{quotation}/market/opinion', [PrivateCarMarketController::class, 'opinion'])->name('quotations.market.opinion');
        Route::post('/quotations/{quotation}/market/sale', [PrivateCarMarketController::class, 'sale'])->name('quotations.market.sale');
        Route::post('/quotations/{quotation}/select-quote', [InternalQuoteController::class, 'selectInsurerQuote'])->name('quotations.select-quote');
        Route::post('/quotations/{quotation}/discount-approvals', [DiscountApprovalController::class, 'store'])->name('quotations.discount-approvals.store');
        Route::post('/quotations/{quotation}/fee-adjustments', [DiscountApprovalController::class, 'fee'])->name('quotations.fee-adjustments.store');
        Route::post('/quotations/{quotation}/discount-approvals/{approval}', [DiscountApprovalController::class, 'decide'])->name('quotations.discount-approvals.decide');
        Route::post('/quotations/{quotation}/referrals', [BrokerReferralController::class, 'store'])->name('quotations.referrals.store');
        Route::post('/quotations/{quotation}/referrals/{referral}', [BrokerReferralController::class, 'decide'])->name('quotations.referrals.decide');
        Route::post('/quotations/{quotation}/recalculate-price', [InternalQuoteController::class, 'recalculateInsurerPrice'])->name('quotations.recalculate-price');
        Route::post('/quotations/{quotation}/clear-quote', [InternalQuoteController::class, 'clearInsurerQuote'])->name('quotations.clear-quote');
        Route::post('/quotations/{quotation}/handoff', [InternalQuoteController::class, 'simulateHandoff'])->name('quotations.handoff');
        Route::post('/quotations/{quotation}/open-gi-transfer', [OpenGiInterchangeController::class, 'store'])->name('quotations.open-gi-transfer');
        Route::post('/quotations/{quotation}/open-gi-uat-preview', [OpenGiInterchangeController::class, 'previewProbe'])->name('quotations.open-gi-uat-preview');
        Route::post('/quotations/{quotation}/open-gi-uat-transfer', [OpenGiInterchangeController::class, 'transmitProbe'])->name('quotations.open-gi-uat-transfer');
        Route::post('/quotations/{quotation}/open-gi-uat-verify', [OpenGiInterchangeController::class, 'verifyProbe'])->name('quotations.open-gi-uat-verify');
        Route::get('/quotations/{quotation}/purchase', [InternalQuoteController::class, 'purchase'])->name('quotations.purchase');
        Route::post('/quotations/{quotation}/purchase', [InternalQuoteController::class, 'storePurchase'])->name('quotations.purchase.store');
        Route::post('/quotations/{quotation}/submissions', [UnderwriterSubmissionController::class, 'store'])->name('quotations.submissions.store');
        Route::post('/quotations/{quotation}/submissions/open-drafts', [UnderwriterSubmissionController::class, 'openDrafts'])->name('quotations.submissions.open-drafts');
        Route::put('/quotations/{quotation}/submissions/{submission}', [UnderwriterSubmissionController::class, 'update'])->name('quotations.submissions.update');
        Route::post('/quotations/{quotation}/submissions/{submission}/sent', [UnderwriterSubmissionController::class, 'sent'])->name('quotations.submissions.sent');
        Route::post('/quotations/{quotation}/submissions/{submission}/responses', [UnderwriterSubmissionController::class, 'respond'])->name('quotations.submissions.responses');
        Route::put('/quotations/{quotation}/submissions/{submission}/responses/{response}', [UnderwriterSubmissionController::class, 'reviseResponse'])->name('quotations.submissions.responses.update');
        Route::post('/quotations/{quotation}/submissions/{submission}/select', [UnderwriterSubmissionController::class, 'select'])->name('quotations.submissions.select');
        Route::post('/quotations/{quotation}/submissions/{submission}/follow-up', [UnderwriterSubmissionController::class, 'followUp'])->name('quotations.submissions.follow-up');
        Route::post('/quotations/{quotation}/submissions/{submission}/close', [UnderwriterSubmissionController::class, 'close'])->name('quotations.submissions.close');
        Route::post('/quotations/{quotation}/submissions/{submission}/reassign', [UnderwriterSubmissionController::class, 'reassign'])->name('quotations.submissions.reassign');
        Route::post('/quotations/{quotation}/submissions/{submission}/documents', [UnderwriterSubmissionController::class, 'storeDocument'])->name('quotations.submissions.documents.store');
        Route::get('/quotations/{quotation}/submissions/{submission}/documents/{document}', [UnderwriterSubmissionController::class, 'downloadDocument'])->name('quotations.submissions.documents.show');
        Route::post('/quotations/{quotation}/external-quotes', [ExternalMarketQuoteController::class, 'store'])->name('quotations.external-quotes.store');
        Route::put('/quotations/{quotation}/external-quotes/{externalQuote}', [ExternalMarketQuoteController::class, 'update'])->name('quotations.external-quotes.update');
        Route::post('/quotations/{quotation}/summaries', [UnderwriterSubmissionController::class, 'summarise'])->name('quotations.summaries.store');
        Route::get('/quotations/{quotation}/submissions/{submission}/export', [UnderwriterSubmissionController::class, 'export'])->name('quotations.submissions.export');
    });

    Route::middleware('permission:policies.create')->group(function () {
        Route::get('/policies/create', [InsurancePolicyController::class, 'create'])->name('policies.create');
        Route::post('/policies', [InsurancePolicyController::class, 'store'])->name('policies.store');
    });
    Route::middleware('permission:policies.view')->group(function () {
        Route::get('/policies', [InsurancePolicyController::class, 'index'])->name('policies.index');
        Route::get('/policies/{insurancePolicy}', [InsurancePolicyController::class, 'show'])->name('policies.show');
        Route::post('/policies/{insurancePolicy}/notes', [FileNoteController::class, 'storeForPolicy'])->name('policies.notes.store');
        Route::post('/policies/{insurancePolicy}/documents', [InsurancePolicyController::class, 'storeDocument'])->middleware('permission:documents.manage')->name('policies.documents.store');
    });

    Route::get('/renewals', [RenewalController::class, 'index'])->middleware('permission:renewals.view')->name('renewals.index');

    Route::middleware('permission:tasks.manage')->group(function () {
        Route::get('/tasks/create', [TaskController::class, 'create'])->name('tasks.create');
        Route::post('/tasks', [TaskController::class, 'store'])->name('tasks.store');
        Route::patch('/tasks/{task}/status', [TaskController::class, 'updateStatus'])->name('tasks.status');
        Route::patch('/tasks/{task}/reschedule', [TaskController::class, 'reschedule'])->name('tasks.reschedule');
        Route::post('/tasks/{task}/notes', [TaskController::class, 'note'])->name('tasks.note');
        Route::patch('/tasks/{task}/reassign', [TaskController::class, 'reassign'])->name('tasks.reassign');
    });
    Route::middleware('permission:tasks.view')->group(function () {
        Route::get('/tasks', [TaskController::class, 'index'])->name('tasks.index');
        Route::get('/tasks/{task}', [TaskController::class, 'show'])->name('tasks.show');
    });

    Route::get('/communications', [CommunicationController::class, 'index'])->middleware('permission:communications.view')->name('communications.index');
    Route::get('/products', [ProductController::class, 'index'])->middleware('permission:products.view')->name('products.index');
    Route::get('/underwriters', [UnderwriterDirectoryController::class, 'index'])->middleware('permission:underwriters.view')->name('underwriters.index');
    Route::get('/underwriters/matrix', [InsurerMatrixController::class, 'index'])->middleware('permission:underwriters.view')->name('underwriters.matrix.index');
    Route::get('/underwriters/matrix/{entry}', [InsurerMatrixController::class, 'show'])->middleware('permission:underwriters.view')->name('underwriters.matrix.show');
    Route::post('/underwriters/matrix', [InsurerMatrixController::class, 'store'])->middleware('permission:underwriters.manage')->name('underwriters.matrix.store');
    Route::put('/underwriters/matrix/{entry}', [InsurerMatrixController::class, 'update'])->middleware('permission:underwriters.manage')->name('underwriters.matrix.update');
    Route::post('/underwriters/matrix/{entry}/status', [InsurerMatrixController::class, 'status'])->middleware('permission:underwriters.manage')->name('underwriters.matrix.status');
    Route::post('/underwriters/matrix/{entry}/rules', [InsurerMatrixController::class, 'storeRule'])->middleware('permission:underwriters.manage')->name('underwriters.matrix.rules.store');
    Route::put('/underwriters/matrix/{entry}/rules/{rule}', [InsurerMatrixController::class, 'updateRule'])->middleware('permission:underwriters.manage')->name('underwriters.matrix.rules.update');
    Route::post('/underwriters/matrix/{entry}/rules/{rule}/approve', [InsurerMatrixController::class, 'approveRule'])->middleware('permission:underwriters.manage')->name('underwriters.matrix.rules.approve');
    Route::post('/underwriters/matrix/{entry}/rules/{rule}/deactivate', [InsurerMatrixController::class, 'deactivateRule'])->middleware('permission:underwriters.manage')->name('underwriters.matrix.rules.deactivate');
    Route::post('/underwriters/matrix/{entry}/quote-emails', [InsurerMatrixController::class, 'storeQuoteRecipient'])->middleware('permission:underwriters.manage')->name('underwriters.matrix.quote-emails.store');
    Route::put('/underwriters/matrix/{entry}/quote-emails/{recipient}', [InsurerMatrixController::class, 'updateQuoteRecipient'])->middleware('permission:underwriters.manage')->name('underwriters.matrix.quote-emails.update');
    Route::delete('/underwriters/matrix/{entry}/quote-emails/{recipient}', [InsurerMatrixController::class, 'destroyQuoteRecipient'])->middleware('permission:underwriters.manage')->name('underwriters.matrix.quote-emails.destroy');
    Route::post('/underwriters/matrix/{entry}/quote-emails/{recipient}/status', [InsurerMatrixController::class, 'updateQuoteRecipientStatus'])->middleware('permission:underwriters.manage')->name('underwriters.matrix.quote-emails.status');
    Route::post('/underwriters/matrix/{entry}/documents', [InsurerMatrixController::class, 'storeDocument'])->middleware('permission:underwriters.manage')->name('underwriters.matrix.documents.store');
    Route::put('/underwriters/matrix/{entry}/documents/{schemeDocument}', [InsurerMatrixController::class, 'updateDocument'])->middleware('permission:underwriters.manage')->name('underwriters.matrix.documents.update');
    Route::post('/underwriters/matrix/{entry}/documents/{schemeDocument}/status', [InsurerMatrixController::class, 'updateDocumentStatus'])->middleware('permission:underwriters.manage')->name('underwriters.matrix.documents.status');
    Route::get('/underwriters/matrix/{entry}/documents/{schemeDocument}', [InsurerMatrixController::class, 'downloadDocument'])->middleware('permission:underwriters.view')->name('underwriters.matrix.documents.download');
    Route::post('/underwriters/matrix/{entry}/documents/choose', [InsurerMatrixController::class, 'chooseDocuments'])->middleware('permission:quotes.create')->name('underwriters.matrix.documents.choose');
    Route::middleware('permission:email_intelligence.view')->group(function () {
        Route::get('/email-intelligence', [EmailIntelligenceController::class, 'index'])->name('email-intelligence.index');
    });
    Route::middleware('permission:email_intelligence.review')->group(function () {
        Route::post('/email-intelligence/imports', [EmailIntelligenceController::class, 'import'])->name('email-intelligence.import');
        Route::post('/email-intelligence/uploads', [EmailIntelligenceController::class, 'upload'])->middleware('throttle:10,1')->name('email-intelligence.upload');
        Route::post('/email-intelligence/mailbox', [EmailIntelligenceController::class, 'mailbox'])->name('email-intelligence.mailbox');
        Route::post('/email-intelligence/retention', [EmailIntelligenceController::class, 'retain'])->name('email-intelligence.retention');
        Route::post('/email-intelligence/retention/delete', [EmailIntelligenceController::class, 'deleteExpired'])->name('email-intelligence.retention.delete');
        Route::post('/email-intelligence/samples', [EmailIntelligenceController::class, 'importSamples'])->name('email-intelligence.samples');
        Route::post('/email-intelligence/observations/{historicalMarketResponse}/verify', [EmailIntelligenceController::class, 'verifyObservation'])->name('email-intelligence.observations.verify');
        Route::post('/email-intelligence/observations/{historicalMarketResponse}/reject', [EmailIntelligenceController::class, 'rejectObservation'])->name('email-intelligence.observations.reject');
        Route::post('/email-intelligence/observations/{historicalMarketResponse}/review', [EmailIntelligenceController::class, 'reviewObservation'])->name('email-intelligence.observations.review');
        Route::post('/email-intelligence/observations/{historicalMarketResponse}/edit', [EmailIntelligenceController::class, 'editObservation'])->name('email-intelligence.observations.edit');
        Route::post('/email-intelligence/{importedEmail}/correct', [EmailIntelligenceController::class, 'correct'])->name('email-intelligence.correct');
        Route::post('/email-intelligence/{importedEmail}/confirm', [EmailIntelligenceController::class, 'confirm'])->name('email-intelligence.confirm');
        Route::post('/email-intelligence/{importedEmail}/reject', [EmailIntelligenceController::class, 'reject'])->name('email-intelligence.reject');
        Route::post('/email-intelligence/{importedEmail}/verify', [EmailIntelligenceController::class, 'verify'])->name('email-intelligence.verify');
        Route::post('/email-intelligence/{importedEmail}/resolve', [EmailIntelligenceController::class, 'resolve'])->name('email-intelligence.resolve');
    });
    Route::post('/underwriters', [UnderwriterDirectoryController::class, 'store'])->middleware('permission:underwriters.manage')->name('underwriters.store');
    Route::put('/underwriters/{organisation}', [UnderwriterDirectoryController::class, 'update'])->middleware('permission:underwriters.manage')->name('underwriters.update');
    Route::post('/underwriters/{organisation}/contacts', [UnderwriterDirectoryController::class, 'storeContact'])->middleware('permission:underwriters.manage')->name('underwriters.contacts.store');
    Route::put('/underwriters/{organisation}/contacts/{contact}', [UnderwriterDirectoryController::class, 'updateContact'])->middleware('permission:underwriters.manage')->name('underwriters.contacts.update');
    Route::post('/underwriters/{organisation}/appetites', [UnderwriterDirectoryController::class, 'storeAppetite'])->middleware('permission:underwriters.manage')->name('underwriters.appetites.store');
    Route::get('/command-centre', [CommandCentreController::class, 'index'])->name('command-centre.index');
    Route::get('/product-control', [ProductControlController::class, 'index'])->name('product-control.index');
    Route::get('/product-control/{product}', [ProductControlController::class, 'show'])->name('product-control.show');
    Route::post('/product-control/{product}/availability', [ProductControlController::class, 'storeAvailability'])->name('product-control.availability.store');
    Route::post('/product-control/{product}/channels', [ProductControlController::class, 'storeChannels'])->name('product-control.channels.store');
    Route::post('/product-control/{product}/agreements', [InsurerAgreementController::class, 'store'])->name('product-control.agreements.store');
    Route::post('/insurer-agreements/{agreement}/submit', [InsurerAgreementController::class, 'submit'])->name('insurer-agreements.submit');
    Route::post('/insurer-agreements/{agreement}/approve', [InsurerAgreementController::class, 'approve'])->name('insurer-agreements.approve');
    Route::post('/insurer-agreements/{agreement}/publish', [InsurerAgreementController::class, 'publish'])->name('insurer-agreements.publish');
    Route::post('/product-control/{product}/instructions', [InsurerInstructionController::class, 'store'])->name('product-control.instructions.store');
    Route::post('/insurer-instructions/{instruction}/acknowledge', [InsurerInstructionController::class, 'acknowledge'])->name('insurer-instructions.acknowledge');
    Route::post('/product-control/{product}/rules', [CommercialRuleController::class, 'store'])->name('product-control.rules.store');
    Route::post('/product-control/{product}/simulation', [CommercialRuleController::class, 'simulate'])->name('product-control.simulation');
    Route::post('/commercial-rules/{rule}/validate', [CommercialRuleController::class, 'validateRule'])->name('commercial-rules.validate');
    Route::post('/commercial-rules/{rule}/submit', [CommercialRuleController::class, 'submit'])->name('commercial-rules.submit');
    Route::post('/commercial-rules/{rule}/approve', [CommercialRuleController::class, 'approve'])->name('commercial-rules.approve');
    Route::post('/commercial-rules/{rule}/compliance', [CommercialRuleController::class, 'compliance'])->name('commercial-rules.compliance');
    Route::post('/commercial-rules/{rule}/publish', [CommercialRuleController::class, 'publish'])->name('commercial-rules.publish');
    Route::get('/pricing', [PricingStudioController::class, 'index'])->middleware('permission:pricing.view')->name('pricing.index');
    Route::post('/pricing/sync', [PricingStudioController::class, 'sync'])->middleware('permission:products.configure')->name('pricing.sync');
    Route::get('/pricing/schemes/{scheme}/form', [PricingStudioController::class, 'form'])->middleware('permission:products.configure')->name('pricing.schemes.form');
    Route::put('/pricing/schemes/{scheme}', [PricingStudioController::class, 'update'])->middleware('permission:products.configure')->name('pricing.schemes.update');
    Route::post('/pricing/rules', [PricingRuleController::class, 'store'])->middleware('permission:products.configure')->name('pricing.rules.store');
    Route::put('/pricing/rules/{rule}', [PricingRuleController::class, 'update'])->middleware('permission:products.configure')->name('pricing.rules.update');
    Route::post('/pricing/rules/{rule}/duplicate', [PricingRuleController::class, 'duplicate'])->middleware('permission:products.configure')->name('pricing.rules.duplicate');
    Route::post('/pricing/rules/{rule}/status', [PricingRuleController::class, 'status'])->middleware('permission:products.configure')->name('pricing.rules.status');
    Route::post('/pricing/rules/test', [PricingRuleController::class, 'test'])->middleware('permission:products.configure')->name('pricing.rules.test');
    Route::post('/pricing/sales-controls', [SalesControlController::class, 'store'])->middleware('permission:products.configure')->name('pricing.sales.store');
    Route::post('/pricing/loss-policy', [SalesControlController::class, 'lossPolicy'])->middleware('permission:products.configure')->name('pricing.loss-policy.update');
    Route::get('/commercial', [CommercialInsuranceController::class, 'index'])->middleware('permission:commercial.view')->name('commercial.index');
    Route::get('/finance', [FinanceController::class, 'index'])->middleware('permission:finance.view')->name('finance.index');

    Route::get('/documents', [InsurerDocumentController::class, 'index'])->name('documents.index');
    Route::get('/documents/schemes/{providerScheme}', [InsurerDocumentController::class, 'show'])->name('documents.insurers.show');
    Route::get('/documents/schemes/{providerScheme}/{schemeDocument}', [InsurerDocumentController::class, 'download'])->name('documents.insurers.download');
    Route::get('/documents/{document}/download', [DocumentController::class, 'download'])->middleware('permission:documents.view')->name('documents.download');
    Route::post('/documents/schemes/{providerScheme}', [InsurerDocumentController::class, 'store'])->name('documents.insurers.store');
    Route::put('/documents/schemes/{providerScheme}/{schemeDocument}', [InsurerDocumentController::class, 'update'])->name('documents.insurers.update');
    Route::delete('/documents/schemes/{providerScheme}/{schemeDocument}', [InsurerDocumentController::class, 'destroy'])->name('documents.insurers.destroy');
    Route::post('/documents', [DocumentController::class, 'store'])->middleware('permission:documents.manage')->name('documents.store');

    Route::middleware('permission:claims.view')->group(function () {
        Route::get('/claims', [ClaimController::class, 'index'])->name('claims.index');
    });
    Route::post('/claims', [ClaimController::class, 'store'])->middleware('permission:claims.manage')->name('claims.store');

    Route::get('/reports', [ReportController::class, 'index'])->middleware('permission:reports.view')->name('reports.index');
    Route::get('/intelligence', [IntelligenceController::class, 'index'])->middleware('permission:intelligence.view')->name('intelligence.index');
    Route::get('/intelligence/revenue', [RevenueIntelligenceController::class, 'index'])->middleware('permission:intelligence.view')->name('intelligence.revenue');
    Route::get('/intelligence/revenue/export', [RevenueIntelligenceController::class, 'export'])->middleware('permission:intelligence.view')->name('intelligence.revenue.export');
    Route::post('/intelligence/revenue/state', [RevenueIntelligenceController::class, 'state'])->middleware('permission:intelligence.view')->name('intelligence.revenue.state');
    Route::post('/intelligence/revenue/tasks', [RevenueIntelligenceController::class, 'task'])->middleware('permission:tasks.manage')->name('intelligence.revenue.task');
    Route::get('/intelligence/recovery', [QuoteRecoveryController::class, 'index'])->middleware('permission:quotes.view')->name('recovery.index');
    Route::post('/intelligence/recovery/{quoteRecovery}/assign', [QuoteRecoveryController::class, 'assign'])->middleware('permission:tasks.manage')->name('recovery.assign');
    Route::post('/intelligence/recovery/{quoteRecovery}/contact', [QuoteRecoveryController::class, 'contact'])->middleware('permission:quotes.create')->name('recovery.contact');
    Route::post('/intelligence/recovery/{quoteRecovery}/status', [QuoteRecoveryController::class, 'status'])->middleware('permission:quotes.create')->name('recovery.status');
    Route::post('/intelligence/recovery/{quoteRecovery}/task', [QuoteRecoveryController::class, 'task'])->middleware('permission:tasks.manage')->name('recovery.task');
    Route::post('/quotations/{quotation}/lost-reason', [QuoteRecoveryController::class, 'storeLost'])->middleware('permission:quotes.create')->name('quotations.lost-reason');
    Route::get('/quotations/{quotation}/cover', [CoverComparisonController::class, 'show'])->middleware('permission:quotes.view')->name('quotations.cover');
    Route::post('/documents/cover/{coverStatement}', [CoverReviewController::class, 'update'])->name('documents.cover.review');
    Route::get('/automations', [AutomationController::class, 'index'])->middleware('permission:automations.manage')->name('automations.index');
    Route::post('/automations', [AutomationController::class, 'store'])->middleware('permission:automations.manage')->name('automations.store');
    Route::get('/automations/{automation}', [AutomationController::class, 'edit'])->middleware('permission:automations.manage')->name('automations.edit');
    Route::put('/automations/{automation}', [AutomationController::class, 'update'])->middleware('permission:automations.manage')->name('automations.update');
    Route::post('/automations/{automation}/test', [AutomationController::class, 'test'])->middleware('permission:automations.manage')->name('automations.test');
    Route::get('/sales-coach/quotations', [SalesCoachController::class, 'search'])->middleware(['permission:intelligence.view', 'throttle:30,1'])->name('sales-coach.search');
    Route::post('/sales-coach', [SalesCoachController::class, 'store'])->middleware(['permission:intelligence.view', 'throttle:30,1'])->name('sales-coach.store');
    Route::post('/sales-coach/feedback', [SalesCoachController::class, 'feedback'])->middleware(['permission:intelligence.view', 'throttle:20,1'])->name('sales-coach.feedback');
    Route::get('/intelligence/coach-feedback', [CoachFeedbackController::class, 'index'])->middleware('permission:manager.command_center.view')->name('intelligence.coach-feedback');
    Route::get('/ai', [AiConversationController::class, 'index'])->middleware('permission:ai.use')->name('ai.index');
    Route::post('/ai', [AiConversationController::class, 'store'])->middleware(['permission:ai.use', 'throttle:30,1'])->name('ai.store');
    Route::post('/ai/actions/{action}/confirm', [AiConversationController::class, 'confirm'])->middleware('permission:ai.use')->name('ai.actions.confirm');
    Route::post('/ai/clear', [AiConversationController::class, 'clear'])->middleware('permission:ai.use')->name('ai.clear');

    Route::middleware('permission:users.view')->group(function () {
        Route::get('/users', [UserController::class, 'index'])->name('users.index');
    });
    Route::post('/users/locations', [ApprovedLoginLocationController::class, 'store'])->middleware('permission:users.manage')->name('users.locations.store');
    Route::put('/users/locations/{location}', [ApprovedLoginLocationController::class, 'update'])->middleware('permission:users.manage')->name('users.locations.update');
    Route::delete('/users/locations/{location}', [ApprovedLoginLocationController::class, 'destroy'])->middleware('permission:users.manage')->name('users.locations.destroy');
    Route::post('/users', [UserController::class, 'store'])->middleware('permission:users.manage')->name('users.store');
    Route::put('/users/{user}', [UserController::class, 'update'])->middleware('permission:users.manage')->name('users.update');
    Route::post('/users/{user}/password-reset', [UserController::class, 'resetPassword'])->middleware('permission:users.manage')->name('users.password-reset');

    Route::middleware('permission:users.manage')->group(function () {
        Route::get('/security', [SecurityDashboardController::class, 'index'])->name('security.index');
        Route::get('/security/alerts', [SecurityDashboardController::class, 'alerts'])->name('security.alerts');
        Route::put('/security/alerts/{alert}', [SecurityDashboardController::class, 'updateAlert'])->name('security.alerts.update');
        Route::get('/security/events', [SecurityDashboardController::class, 'events'])->name('security.events');
        Route::get('/security/blocked', [SecurityDashboardController::class, 'blocks'])->name('security.blocks');
        Route::post('/security/blocked/{block}/release', [SecurityDashboardController::class, 'release'])->name('security.blocks.release');
        Route::get('/security/rules', [SecurityDashboardController::class, 'rules'])->name('security.rules');
        Route::put('/security/rules/{rule}', [SecurityDashboardController::class, 'updateRule'])->name('security.rules.update');
    });

    Route::middleware('permission:brands.view')->group(function () {
        Route::get('/brands', [BrandController::class, 'index'])->name('brands.index');
        Route::put('/brands/{brand}', [BrandController::class, 'update'])->middleware('permission:brands.manage')->name('brands.update');
        Route::get('/brands/{brand}', [BrandController::class, 'show'])->name('brands.show');
    });

    Route::middleware('permission:integrations.uat-rate')->group(function () {
        Route::get('/dev/nvt-private-car', [NvtPrivateCarProbeController::class, 'show'])->name('dev.nvt-private-car');
        Route::post('/dev/nvt-private-car', [NvtPrivateCarProbeController::class, 'store'])->name('dev.nvt-private-car.store');
    });

    Route::middleware('permission:integrations.manage')->group(function () {
        Route::get('/open-gi-test', [OpenGiProspectTestController::class, 'create'])
            ->name('open-gi-test.create');

        Route::post('/open-gi-test', [OpenGiProspectTestController::class, 'testExport'])
            ->middleware('throttle:5,1')
            ->name('open-gi-test.export');
    });

    Route::middleware('permission:integrations.view')->group(function () {
        Route::get('/integrations', [IntegrationController::class, 'index'])->name('integrations.index');
        Route::get('/integrations/microsoft-365', [MicrosoftMailboxController::class, 'show'])->name('integrations.microsoft');
        Route::post('/integrations/microsoft-365/connect', [MicrosoftMailboxController::class, 'connect'])->middleware('permission:integrations.manage')->name('integrations.microsoft.connect');
        Route::get('/integrations/microsoft-365/callback', [MicrosoftMailboxController::class, 'callback'])->middleware('permission:integrations.manage')->name('integrations.microsoft.callback');
        Route::post('/integrations/microsoft-365/disconnect', [MicrosoftMailboxController::class, 'disconnect'])->middleware('permission:integrations.manage')->name('integrations.microsoft.disconnect');
        Route::post('/integrations/microsoft-365/test', [MicrosoftMailboxController::class, 'test'])->middleware('permission:integrations.manage')->name('integrations.microsoft.test');
        Route::post('/integrations/microsoft-365/sync', [MicrosoftMailboxController::class, 'sync'])->middleware('permission:integrations.manage')->name('integrations.microsoft.sync');
        Route::get('/integrations/microsoft-365/messages/{message}', [MicrosoftMailboxController::class, 'message'])->middleware('permission:integrations.manage')->name('integrations.microsoft.message');
        Route::post('/integrations/microsoft-365/messages/{message}/link', [MicrosoftMailboxController::class, 'link'])->middleware('permission:integrations.manage')->name('integrations.microsoft.link');
        Route::post('/integrations/microsoft-365/messages/{message}/attachments', [MicrosoftMailboxController::class, 'retryAttachments'])->middleware('permission:integrations.manage')->name('integrations.microsoft.attachments');
        Route::post('/integrations/microsoft-365/messages/{message}/extract', [MicrosoftMailboxController::class, 'extract'])->middleware('permission:integrations.manage')->name('integrations.microsoft.extract');
        Route::post('/integrations/microsoft-365/messages/{message}/reread', [MicrosoftMailboxController::class, 'reread'])->middleware('permission:integrations.manage')->name('integrations.microsoft.reread');
        Route::post('/integrations/microsoft-365/messages/{message}/extraction', [MicrosoftMailboxController::class, 'reviseExtraction'])->middleware('permission:integrations.manage')->name('integrations.microsoft.extraction');
        Route::post('/integrations/microsoft-365/messages/{message}/approve', [MicrosoftMailboxController::class, 'approveExtraction'])->middleware('permission:integrations.manage')->name('integrations.microsoft.approve');
        Route::post('/integrations/microsoft-365/messages/{message}/manual', [MicrosoftMailboxController::class, 'recordManually'])->middleware('permission:integrations.manage')->name('integrations.microsoft.manual');
        Route::post('/integrations/microsoft-365/messages/{message}/correct', [MicrosoftMailboxController::class, 'correctExtraction'])->middleware('permission:integrations.manage')->name('integrations.microsoft.correct');
        Route::post('/integrations/microsoft-365/messages/{message}/reject', [MicrosoftMailboxController::class, 'rejectExtraction'])->middleware('permission:integrations.manage')->name('integrations.microsoft.reject');
        Route::get('/integrations/hosted-quotes', [HostedQuotesController::class, 'show'])->name('integrations.hosted-quotes');
        Route::get('/integrations/open-gi', [OpenGiInterchangeController::class, 'show'])->name('integrations.open-gi');
        Route::post('/integrations/hosted-quotes/fixtures', [HostedQuotesController::class, 'refreshFixtures'])->middleware('permission:integrations.manage')->name('integrations.hosted-quotes.refresh');
        Route::post('/integrations/hosted-quotes/motor-list-names', [HostedQuotesController::class, 'authorisedMotorListNames'])->middleware('permission:integrations.manage')->name('integrations.hosted-quotes.motor-list-names');
        Route::post('/integrations/hosted-quotes/motor-enumerations', [HostedQuotesController::class, 'retrieveMotorEnumerations'])->middleware('permission:integrations.manage')->name('integrations.hosted-quotes.motor-enumerations');
        Route::get('/integrations/events', [IngestionEventController::class, 'index'])->name('integrations.events.index');
        Route::get('/integrations/events/{ingestionEvent}', [IngestionEventController::class, 'show'])->name('integrations.events.show');
        Route::get('/integrations/{provider}', [IntegrationController::class, 'show'])->name('integrations.show');
    });
    Route::post('/integrations/events/{ingestionEvent}/replay', [IngestionEventController::class, 'replay'])
        ->middleware('permission:integrations.manage')
        ->name('integrations.events.replay');

    Route::get('/settings', [SettingsController::class, 'index'])->middleware('permission:settings.view')->name('settings.index');
    Route::get('/settings/ai', [AiConfigurationController::class, 'index'])->middleware('permission:settings.view')->name('settings.ai');
    Route::get('/ai/hub', [AiHubController::class, 'index'])->middleware('permission:intelligence.view')->name('ai.hub');
    Route::put('/ai/hub/{key}', [AiHubController::class, 'update'])->middleware('permission:settings.manage')->name('ai.hub.update');
    Route::post('/ai/hub/{key}/test', [AiHubController::class, 'test'])->middleware('permission:settings.manage')->name('ai.hub.test');
    Route::post('/ai/hub/knowledge', [AiHubController::class, 'storeKnowledge'])->middleware('permission:settings.manage')->name('ai.hub.knowledge.store');
    Route::post('/ai/hub/insurer-replies', [AiHubController::class, 'storeReplyExample'])->middleware('permission:settings.manage')->name('ai.hub.replies.store');
    Route::post('/ai/hub/knowledge/{knowledge}/approve', [AiHubController::class, 'approveKnowledge'])->middleware('permission:settings.manage')->name('ai.hub.knowledge.approve');
    Route::post('/ai/hub/knowledge/{knowledge}/withdraw', [AiHubController::class, 'withdrawKnowledge'])->middleware('permission:settings.manage')->name('ai.hub.knowledge.withdraw');
    Route::post('/settings/ai/connection-test', [AiConfigurationController::class, 'test'])->middleware(['permission:settings.manage', 'throttle:5,1'])->name('settings.ai.test');
    Route::post('/settings/ai/emergency', [AiConfigurationController::class, 'emergency'])->middleware('permission:settings.manage')->name('settings.ai.emergency');
    Route::post('/settings/ai/categories', [AiConfigurationController::class, 'category'])->middleware('permission:settings.manage')->name('settings.ai.category');
    Route::put('/settings/payment-terms', [SettingsController::class, 'updatePaymentTerms'])->middleware('permission:settings.view')->name('settings.payment-terms');
    Route::put('/settings/quotation-prefix', [SettingsController::class, 'updateQuotationPrefix'])->middleware('permission:settings.manage')->name('settings.quotation-prefix');
    Route::put('/settings/call-scripts', [SettingsController::class, 'updateCallScripts'])->middleware('permission:settings.manage')->name('settings.call-scripts');
    Route::put('/settings/navigation', [SettingsController::class, 'updateNavigation'])->middleware('permission:settings.manage')->name('settings.navigation');
});
