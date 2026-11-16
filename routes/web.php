<?php

use App\Http\Controllers\AddressLookupController;
use App\Http\Controllers\AiConfigurationController;
use App\Http\Controllers\AiConversationController;
use App\Http\Controllers\AiHubController;
use App\Http\Controllers\Auth\LoginController;
use App\Http\Controllers\Auth\MfaController;
use App\Http\Controllers\Auth\NewPasswordController;
use App\Http\Controllers\BrandController;
use App\Http\Controllers\BrandSwitchController;
use App\Http\Controllers\ClaimController;
use App\Http\Controllers\CoachFeedbackController;
use App\Http\Controllers\CommandCentreController;
use App\Http\Controllers\CommercialInsuranceController;
use App\Http\Controllers\CommercialRuleController;
use App\Http\Controllers\CommunicationController;
use App\Http\Controllers\CustomerAddressController;
use App\Http\Controllers\CustomerController;
use App\Http\Controllers\CustomerNoteController;
use App\Http\Controllers\CustomerPortalController;
use App\Http\Controllers\CustomerRelationshipController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\DocumentController;
use App\Http\Controllers\EmailIntelligenceController;
use App\Http\Controllers\ExternalMarketQuoteController;
use App\Http\Controllers\FinanceController;
use App\Http\Controllers\HostedQuotesController;
use App\Http\Controllers\IngestionEventController;
use App\Http\Controllers\InsurancePolicyController;
use App\Http\Controllers\InsurerAgreementController;
use App\Http\Controllers\InsurerInstructionController;
use App\Http\Controllers\IntegrationController;
use App\Http\Controllers\IntelligenceController;
use App\Http\Controllers\InternalQuoteController;
use App\Http\Controllers\IonadAccessCodeController;
use App\Http\Controllers\IonadExtensionConnectController;
use App\Http\Controllers\IonadExtensionTokenController;
use App\Http\Controllers\NotificationController;
use App\Http\Controllers\NvtPrivateCarProbeController;
use App\Http\Controllers\OpenGiQuoteDiagnosticController;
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
use App\Http\Controllers\RenewalController;
use App\Http\Controllers\ReportController;
use App\Http\Controllers\SalesCoachController;
use App\Http\Controllers\SearchController;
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

Route::middleware(['auth', 'mfa', 'brand'])->group(function () {
    Route::get('/dashboard', [DashboardController::class, 'index'])->name('dashboard');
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
        Route::get('/quotations/{quotation}', [QuotationController::class, 'show'])->name('quotations.show');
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
        Route::post('/quotations/{quotation}/clear-quote', [InternalQuoteController::class, 'clearInsurerQuote'])->name('quotations.clear-quote');
        Route::post('/quotations/{quotation}/handoff', [InternalQuoteController::class, 'simulateHandoff'])->name('quotations.handoff');
        Route::get('/quotations/{quotation}/purchase', [InternalQuoteController::class, 'purchase'])->name('quotations.purchase');
        Route::post('/quotations/{quotation}/submissions', [UnderwriterSubmissionController::class, 'store'])->name('quotations.submissions.store');
        Route::put('/quotations/{quotation}/submissions/{submission}', [UnderwriterSubmissionController::class, 'update'])->name('quotations.submissions.update');
        Route::post('/quotations/{quotation}/submissions/{submission}/sent', [UnderwriterSubmissionController::class, 'sent'])->name('quotations.submissions.sent');
        Route::post('/quotations/{quotation}/submissions/{submission}/responses', [UnderwriterSubmissionController::class, 'respond'])->name('quotations.submissions.responses');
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
    });

    Route::get('/renewals', [RenewalController::class, 'index'])->middleware('permission:renewals.view')->name('renewals.index');

    Route::middleware('permission:tasks.manage')->group(function () {
        Route::get('/tasks/create', [TaskController::class, 'create'])->name('tasks.create');
        Route::post('/tasks', [TaskController::class, 'store'])->name('tasks.store');
        Route::patch('/tasks/{task}/status', [TaskController::class, 'updateStatus'])->name('tasks.status');
    });
    Route::middleware('permission:tasks.view')->group(function () {
        Route::get('/tasks', [TaskController::class, 'index'])->name('tasks.index');
        Route::get('/tasks/{task}', [TaskController::class, 'show'])->name('tasks.show');
    });

    Route::get('/communications', [CommunicationController::class, 'index'])->middleware('permission:communications.view')->name('communications.index');
    Route::get('/products', [ProductController::class, 'index'])->middleware('permission:products.view')->name('products.index');
    Route::get('/underwriters', [UnderwriterDirectoryController::class, 'index'])->middleware('permission:underwriters.view')->name('underwriters.index');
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
    Route::post('/underwriters/{organisation}/contacts', [UnderwriterDirectoryController::class, 'storeContact'])->middleware('permission:underwriters.manage')->name('underwriters.contacts.store');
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
    Route::get('/commercial', [CommercialInsuranceController::class, 'index'])->middleware('permission:commercial.view')->name('commercial.index');
    Route::get('/finance', [FinanceController::class, 'index'])->middleware('permission:finance.view')->name('finance.index');

    Route::middleware('permission:documents.view')->group(function () {
        Route::get('/documents', [DocumentController::class, 'index'])->name('documents.index');
        Route::get('/documents/{document}/download', [DocumentController::class, 'download'])->name('documents.download');
    });
    Route::post('/documents', [DocumentController::class, 'store'])->middleware('permission:documents.manage')->name('documents.store');

    Route::middleware('permission:claims.view')->group(function () {
        Route::get('/claims', [ClaimController::class, 'index'])->name('claims.index');
    });
    Route::post('/claims', [ClaimController::class, 'store'])->middleware('permission:claims.manage')->name('claims.store');

    Route::get('/reports', [ReportController::class, 'index'])->middleware('permission:reports.view')->name('reports.index');
    Route::get('/intelligence', [IntelligenceController::class, 'index'])->middleware('permission:intelligence.view')->name('intelligence.index');
    Route::get('/sales-coach/quotations', [SalesCoachController::class, 'search'])->middleware(['permission:intelligence.view', 'throttle:30,1'])->name('sales-coach.search');
    Route::post('/sales-coach', [SalesCoachController::class, 'store'])->middleware(['permission:intelligence.view', 'throttle:30,1'])->name('sales-coach.store');
    Route::post('/sales-coach/feedback', [SalesCoachController::class, 'feedback'])->middleware(['permission:intelligence.view', 'throttle:20,1'])->name('sales-coach.feedback');
    Route::get('/intelligence/coach-feedback', [CoachFeedbackController::class, 'index'])->middleware('permission:manager.command_center.view')->name('intelligence.coach-feedback');
    Route::get('/ai', [AiConversationController::class, 'index'])->middleware('permission:ai.use')->name('ai.index');
    Route::post('/ai', [AiConversationController::class, 'store'])->middleware('permission:ai.use')->name('ai.store');

    Route::middleware('permission:users.view')->group(function () {
        Route::get('/users', [UserController::class, 'index'])->name('users.index');
    });
    Route::post('/users', [UserController::class, 'store'])->middleware('permission:users.manage')->name('users.store');
    Route::put('/users/{user}', [UserController::class, 'update'])->middleware('permission:users.manage')->name('users.update');
    Route::post('/users/{user}/password-reset', [UserController::class, 'resetPassword'])->middleware('permission:users.manage')->name('users.password-reset');

    Route::middleware('permission:brands.view')->group(function () {
        Route::get('/brands', [BrandController::class, 'index'])->name('brands.index');
        Route::get('/brands/{brand}', [BrandController::class, 'show'])->name('brands.show');
    });

    Route::middleware('permission:integrations.uat-rate')->group(function () {
        Route::get('/dev/nvt-private-car', [NvtPrivateCarProbeController::class, 'show'])->name('dev.nvt-private-car');
        Route::post('/dev/nvt-private-car', [NvtPrivateCarProbeController::class, 'store'])->name('dev.nvt-private-car.store');
    });

    Route::middleware('permission:integrations.view')->group(function () {
        Route::get('/integrations', [IntegrationController::class, 'index'])->name('integrations.index');
        Route::get('/integrations/hosted-quotes', [HostedQuotesController::class, 'show'])->name('integrations.hosted-quotes');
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
    Route::post('/ai/hub/knowledge/{knowledge}/approve', [AiHubController::class, 'approveKnowledge'])->middleware('permission:settings.manage')->name('ai.hub.knowledge.approve');
    Route::post('/ai/hub/knowledge/{knowledge}/withdraw', [AiHubController::class, 'withdrawKnowledge'])->middleware('permission:settings.manage')->name('ai.hub.knowledge.withdraw');
    Route::post('/settings/ai/connection-test', [AiConfigurationController::class, 'test'])->middleware(['permission:settings.manage', 'throttle:5,1'])->name('settings.ai.test');
    Route::post('/settings/ai/emergency', [AiConfigurationController::class, 'emergency'])->middleware('permission:settings.manage')->name('settings.ai.emergency');
    Route::post('/settings/ai/categories', [AiConfigurationController::class, 'category'])->middleware('permission:settings.manage')->name('settings.ai.category');
    Route::put('/settings/payment-terms', [SettingsController::class, 'updatePaymentTerms'])->middleware('permission:settings.view')->name('settings.payment-terms');
    Route::put('/settings/quotation-prefix', [SettingsController::class, 'updateQuotationPrefix'])->middleware('permission:settings.manage')->name('settings.quotation-prefix');
});
