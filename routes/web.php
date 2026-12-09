<?php

use App\Http\Controllers\Web\AiEmployeeWebController;
use App\Http\Controllers\Web\OnboardingWebController;
use App\Http\Controllers\Web\AiMessagesWebController;
use App\Http\Controllers\Web\AnalyticsWebController;
use App\Http\Controllers\Web\AutoResponsesWebController;
use App\Http\Controllers\Web\CalendarWebController;
use App\Http\Controllers\Web\CallsWebController;
use App\Http\Controllers\Web\CampaignsWebController;
use App\Http\Controllers\Web\CompetitorFollowersWebController;
use App\Http\Controllers\Web\ContentWebController;
use App\Http\Controllers\Web\InspirationWebController;
use App\Http\Controllers\Web\ConversationsWebController;
use App\Http\Controllers\Web\DashboardController;
use App\Http\Controllers\Web\IntegrationWebController;
use App\Http\Controllers\Web\LeadsWebController;
use App\Http\Controllers\Web\OutreachAiWebController;
use App\Http\Controllers\Web\OutreachEnrichmentWebController;
use App\Http\Controllers\Web\OutreachImportListWebController;
use App\Http\Controllers\Web\OutreachWebController;
use App\Http\Controllers\Web\TeamWebController;
use App\Http\Controllers\Web\UnifiedInboxWebController;
use App\V2\Outreach\OutreachChannelRegistry;
use Illuminate\Support\Facades\Route;

$enabledInboxPlatforms = implode('|', OutreachChannelRegistry::inboxPlatforms()) ?: '__none__';
$enabledIntegrationChannels = implode('|', OutreachChannelRegistry::enabledChannelKeys()) ?: '__none__';

Route::get('/', function () {
    return redirect()->route(request()->user() ? 'dashboard' : 'login');
})->name('home');

Route::inertia('privacy-policy', 'public/PrivacyPolicy')->name('privacy-policy');

require __DIR__.'/billing.php';

Route::get('team/accept/{token}', [TeamWebController::class, 'showAcceptInvite'])->name('team.accept.show');

Route::get('book/{token}', [\App\Http\Controllers\Web\CallBookingWebController::class, 'show'])->name('book.show');
Route::post('book/{token}', [\App\Http\Controllers\Web\CallBookingWebController::class, 'store'])->name('book.store');

Route::middleware(['auth', 'verified', 'entitlement:FE'])->group(function () use ($enabledInboxPlatforms, $enabledIntegrationChannels) {
    Route::get('dashboard', [DashboardController::class, 'index'])->name('dashboard');

    Route::get('ai-employee', [AiEmployeeWebController::class, 'index'])->name('ai-employee.index');
    Route::get('ai-employee/activity', [AiEmployeeWebController::class, 'activityPage'])->name('ai-employee.activity');
    Route::get('ai-employee/widget/bootstrap', [AiEmployeeWebController::class, 'widgetBootstrap'])->name('ai-employee.widget.bootstrap');
    Route::post('ai-employee/settings', [AiEmployeeWebController::class, 'updateSettings'])->name('ai-employee.settings.update');
    Route::post('ai-employee/chat', [AiEmployeeWebController::class, 'chat'])->name('ai-employee.chat');
    Route::post('ai-employee/chat/clear', [AiEmployeeWebController::class, 'clearChat'])->name('ai-employee.chat.clear');
    Route::get('ai-employee/messages', [AiEmployeeWebController::class, 'messages'])->name('ai-employee.messages');
    Route::get('ai-employee/attention', [AiEmployeeWebController::class, 'attention'])->name('ai-employee.attention');
    Route::get('ai-employee/nurture', [AiEmployeeWebController::class, 'nurture'])->name('ai-employee.nurture');
    Route::get('ai-employee/actions', [AiEmployeeWebController::class, 'actionHistory'])->name('ai-employee.actions');
    Route::post('ai-employee/actions/{id}/undo', [AiEmployeeWebController::class, 'undoAction'])->name('ai-employee.actions.undo');
    Route::post('ai-employee/inbox/draft-reply', [AiEmployeeWebController::class, 'draftInboxReply'])->name('ai-employee.inbox.draft-reply');
    Route::post('ai-employee/inbox/next-action', [AiEmployeeWebController::class, 'stageNextBestAction'])->name('ai-employee.inbox.next-action');
    Route::get('ai-employee/whatsapp/status', [AiEmployeeWebController::class, 'whatsAppStatus'])->name('ai-employee.whatsapp.status');
    Route::post('ai-employee/whatsapp/link', [AiEmployeeWebController::class, 'createWhatsAppLink'])->name('ai-employee.whatsapp.link');
    Route::delete('ai-employee/whatsapp/link', [AiEmployeeWebController::class, 'disconnectWhatsApp'])->name('ai-employee.whatsapp.disconnect');
    Route::post('ai-employee/approvals/decide', [AiEmployeeWebController::class, 'decideApproval'])->name('ai-employee.approvals.decide');
    Route::post('ai-employee/execute-plan', [AiEmployeeWebController::class, 'stageExecutePlan'])->name('ai-employee.execute-plan');

    Route::get('onboarding/status', [OnboardingWebController::class, 'status'])->name('onboarding.status');
    Route::post('onboarding/chat', [OnboardingWebController::class, 'chat'])->name('onboarding.chat');
    Route::post('onboarding/goal', [OnboardingWebController::class, 'selectGoal'])->name('onboarding.goal');
    Route::post('onboarding/connect/{channel}', [OnboardingWebController::class, 'connect'])->name('onboarding.connect');
    Route::post('onboarding/complete', [OnboardingWebController::class, 'complete'])->name('onboarding.complete');
    Route::post('onboarding/dismiss', [OnboardingWebController::class, 'dismiss'])->name('onboarding.dismiss');
    Route::post('onboarding/skip-whatsapp', [OnboardingWebController::class, 'skipWhatsappCommand'])->name('onboarding.skip-whatsapp');
    Route::post('onboarding/business-profile', [OnboardingWebController::class, 'businessProfile'])->name('onboarding.business-profile');
    Route::post('onboarding/conversion-assets', [OnboardingWebController::class, 'conversionAssets'])->name('onboarding.conversion-assets');

    Route::inertia('tutorials', 'Tutorials')->name('tutorials');

    // Competitor Active Followers (Unipile migration in progress)
    Route::get('competitor-followers', [CompetitorFollowersWebController::class, 'index'])->name('competitor-followers.index');
    Route::post('competitor-followers/fetch', [CompetitorFollowersWebController::class, 'fetch'])->name('competitor-followers.fetch');
    Route::get('competitor-followers/daily-limit', [CompetitorFollowersWebController::class, 'getDailyLimit'])->name('competitor-followers.daily-limit');
    Route::get('competitor-followers/pending-count', [CompetitorFollowersWebController::class, 'getPendingCount'])->name('competitor-followers.pending-count');
    Route::get('competitor-followers/{audienceId}', [CompetitorFollowersWebController::class, 'show'])->whereNumber('audienceId')->name('competitor-followers.show');
    Route::get('competitor-followers/{audienceId}/export', [CompetitorFollowersWebController::class, 'exportCsv'])->whereNumber('audienceId')->name('competitor-followers.export');
    Route::post('competitor-followers/{audienceId}/fetch-email', [CompetitorFollowersWebController::class, 'fetchEmail'])->whereNumber('audienceId')->name('competitor-followers.fetch-email');
    Route::post('competitor-followers/{audienceId}/fetch-email-batch', [CompetitorFollowersWebController::class, 'fetchEmailBatch'])->whereNumber('audienceId')->name('competitor-followers.fetch-email-batch');
    Route::get('competitor-followers/{audienceId}/check-email/{audienceListId}', [CompetitorFollowersWebController::class, 'checkEmail'])->whereNumber('audienceId')->name('competitor-followers.check-email');
    Route::get('competitor-followers/{audienceId}/status', [CompetitorFollowersWebController::class, 'getFetchStatus'])->whereNumber('audienceId')->name('competitor-followers.status');
    Route::delete('competitor-followers/{audienceId}/delete', [CompetitorFollowersWebController::class, 'delete'])->whereNumber('audienceId')->name('competitor-followers.delete');

    // AI Messages (aiwriter library + OpenAI)
    Route::get('ai-messages', [AiMessagesWebController::class, 'index'])->name('aiwriter.index');
    Route::get('ai-messages/new', [AiMessagesWebController::class, 'create'])->name('aiwriter.create');
    Route::post('ai-messages', [AiMessagesWebController::class, 'store'])->name('aiwriter.store');
    Route::post('ai-messages/generate', [AiMessagesWebController::class, 'generate'])->name('aiwriter.generate');
    Route::get('ai-messages/{id}/edit', [AiMessagesWebController::class, 'edit'])->whereNumber('id')->name('aiwriter.edit');
    Route::put('ai-messages/{id}', [AiMessagesWebController::class, 'update'])->whereNumber('id')->name('aiwriter.update');
    Route::delete('ai-messages/{id}', [AiMessagesWebController::class, 'destroy'])->whereNumber('id')->name('aiwriter.delete');

    // Inspiration (viral-post discovery library via RapidAPI)
    Route::get('inspiration', [InspirationWebController::class, 'index'])->name('inspiration.index');
    Route::post('inspiration/fetch', [InspirationWebController::class, 'fetch'])->name('inspiration.fetch');
    Route::post('inspiration/bulk-delete', [InspirationWebController::class, 'bulkDestroy'])->name('inspiration.bulk-destroy');
    Route::post('inspiration/{id}/favorite', [InspirationWebController::class, 'toggleFavorite'])->whereNumber('id')->name('inspiration.favorite');
    Route::post('inspiration/{id}/remix', [InspirationWebController::class, 'remix'])->whereNumber('id')->name('inspiration.remix');
    Route::delete('inspiration/{id}', [InspirationWebController::class, 'destroy'])->whereNumber('id')->name('inspiration.delete');

    // Social Accounts moved to settings — see routes/settings.php

    // Leads (Audience + Sales Navigator lists, email enrichment, export)
    // listId is list_hash (e.g. search-1-eleazar) for SN, or audience_id string for Audience imports.
    $listHashPattern = '[a-zA-Z0-9\-_]+';

    Route::get('leads', [LeadsWebController::class, 'index'])->name('leads');
    Route::post('leads/search-instagram', [LeadsWebController::class, 'searchInstagram'])->name('leads.search-instagram');
    Route::post('leads/search-linkedin', [LeadsWebController::class, 'searchLinkedIn'])->name('leads.search-linkedin');
    Route::get('leads/linkedin-locations', [LeadsWebController::class, 'linkedInLocations'])->name('leads.linkedin-locations');
    Route::post('leads/import-profile', [LeadsWebController::class, 'importFromProfile'])->name('leads.import-profile');
    Route::get('leads/daily-limit', [LeadsWebController::class, 'getDailyLimit'])->name('leads.daily-limit');
    Route::get('leads/pending-count', [LeadsWebController::class, 'getPendingCount'])->name('leads.pending-count');
    Route::put('leads/lists/{id}', [LeadsWebController::class, 'updateList'])->whereNumber('id')->name('leads.lists.update');
    Route::delete('leads/lists/bulk', [LeadsWebController::class, 'removeListsBulk'])->name('leads.lists.bulk-remove');
    Route::delete('leads/lists/{listId}', [LeadsWebController::class, 'removeList'])->where('listId', $listHashPattern)->name('leads.lists.remove');
    Route::delete('leads/bulk', [LeadsWebController::class, 'removeLeadBulk'])->name('leads.bulk-remove');
    Route::delete('leads/lead/{leadId}', [LeadsWebController::class, 'removeLead'])->whereNumber('leadId')->name('leads.lead.remove');
    Route::patch('leads/lead/{leadId}/status', [LeadsWebController::class, 'updateLeadStatus'])->whereNumber('leadId')->name('leads.lead.status');
    Route::get('leads/{listId}', [LeadsWebController::class, 'show'])->where('listId', $listHashPattern)->name('leads.show');
    Route::get('leads/{listId}/export', [LeadsWebController::class, 'export'])->where('listId', $listHashPattern)->name('leads.export');
    Route::post('leads/{listId}/enrich', [LeadsWebController::class, 'enrich'])->where('listId', $listHashPattern)->name('leads.enrich');
    Route::post('leads/{listId}/enrich-batch', [LeadsWebController::class, 'enrichBatch'])->where('listId', $listHashPattern)->name('leads.enrich-batch');
    Route::post('leads/{listId}/find-phones', [LeadsWebController::class, 'findPhones'])->where('listId', $listHashPattern)->name('leads.find-phones');
    Route::post('leads/{listId}/fetch-email', [LeadsWebController::class, 'fetchEmail'])->where('listId', $listHashPattern)->name('leads.fetch-email');
    Route::post('leads/{listId}/fetch-email-batch', [LeadsWebController::class, 'fetchEmailBatch'])->where('listId', $listHashPattern)->name('leads.fetch-email-batch');
    Route::get('leads/{listId}/check-email/{audienceListId}', [LeadsWebController::class, 'checkEmail'])->where('listId', $listHashPattern)->whereNumber('audienceListId')->name('leads.check-email');
    Route::get('campaigns', [CampaignsWebController::class, 'index'])->name('campaigns');
    Route::get('campaigns/status-updates', [CampaignsWebController::class, 'statusUpdates'])->name('campaigns.status-updates');
    Route::get('campaigns/{id}/activity', [CampaignsWebController::class, 'activity'])->whereNumber('id')->name('campaigns.activity');
    Route::get('campaigns/create', [CampaignsWebController::class, 'create'])->name('campaigns.create');
    Route::post('campaigns', [CampaignsWebController::class, 'store'])->name('campaigns.store');
    Route::get('campaigns/{id}', [CampaignsWebController::class, 'show'])->whereNumber('id')->name('campaigns.show');
    Route::get('campaigns/{id}/edit', [CampaignsWebController::class, 'edit'])->whereNumber('id')->name('campaigns.edit');
    Route::put('campaigns/{id}', [CampaignsWebController::class, 'update'])->whereNumber('id')->name('campaigns.update');
    Route::post('campaigns/{id}/activate', [CampaignsWebController::class, 'activate'])->whereNumber('id')->name('campaigns.activate');
    Route::post('campaigns/{id}/lists', [CampaignsWebController::class, 'attachList'])->whereNumber('id')->name('campaigns.lists.attach');
    Route::delete('campaigns/{id}/lists/{listId}', [CampaignsWebController::class, 'detachList'])->whereNumber('id')->whereNumber('listId')->name('campaigns.lists.detach');
    Route::delete('campaigns/{id}', [CampaignsWebController::class, 'destroy'])->whereNumber('id')->name('campaigns.destroy');

    Route::post('outreach/readiness-preview', [OutreachWebController::class, 'readinessPreview'])->name('outreach.readiness-preview');
    Route::post('outreach/ai/content', [OutreachAiWebController::class, 'generateContent'])->name('outreach.ai.content');
    Route::post('outreach/enrich/leads', [OutreachEnrichmentWebController::class, 'enrichLeads'])->name('outreach.enrich.leads');
    Route::post('outreach/enrich/fetch-emails', [OutreachEnrichmentWebController::class, 'enrichLeads'])->name('outreach.enrich.fetch-emails');
    Route::post('outreach/enrich/fetch-phones', [OutreachEnrichmentWebController::class, 'fetchPhones'])->name('outreach.enrich.fetch-phones');
    Route::post('outreach/enrich/prepare-contacts', [OutreachEnrichmentWebController::class, 'prepareContacts'])->name('outreach.enrich.prepare-contacts');
    Route::post('outreach/enrich/verify-whatsapp', [OutreachEnrichmentWebController::class, 'verifyWhatsApp'])->name('outreach.enrich.verify-whatsapp');
    Route::post('outreach/enrich/resolve-handles', [OutreachEnrichmentWebController::class, 'resolveHandles'])->name('outreach.enrich.resolve-handles');
    Route::get('outreach/import-lists/template', [OutreachImportListWebController::class, 'template'])->name('outreach.import-lists.template');
    Route::post('outreach/import-lists', [OutreachImportListWebController::class, 'store'])->name('outreach.import-lists.store');
    Route::get('outreach/import-lists', [OutreachImportListWebController::class, 'index'])->name('outreach.import-lists.index');
    Route::get('outreach', [OutreachWebController::class, 'index'])->name('outreach');
    Route::post('outreach/bulk', [OutreachWebController::class, 'bulkAction'])->name('outreach.bulk');
    Route::get('outreach/create', [OutreachWebController::class, 'create'])->name('outreach.create');
    Route::post('outreach', [OutreachWebController::class, 'store'])->name('outreach.store');
    Route::get('outreach/{id}', [OutreachWebController::class, 'show'])->whereNumber('id')->name('outreach.show');
    Route::post('outreach/{id}/optimize', [OutreachWebController::class, 'optimize'])->whereNumber('id')->name('outreach.optimize');
    Route::get('outreach/{id}/edit', [OutreachWebController::class, 'edit'])->whereNumber('id')->name('outreach.edit');
    Route::put('outreach/{id}', [OutreachWebController::class, 'update'])->whereNumber('id')->name('outreach.update');
    Route::post('outreach/{id}/activate', [OutreachWebController::class, 'activate'])->whereNumber('id')->name('outreach.activate');
    Route::post('outreach/{id}/duplicate', [OutreachWebController::class, 'duplicate'])->whereNumber('id')->name('outreach.duplicate');
    Route::post('outreach/{id}/duplicate-template', [OutreachWebController::class, 'duplicateTemplate'])->whereNumber('id')->name('outreach.duplicate-template');
    Route::delete('outreach/templates/{id}', [OutreachWebController::class, 'destroyTemplate'])->whereNumber('id')->name('outreach.templates.destroy');
    Route::post('outreach/{id}/save-template', [OutreachWebController::class, 'saveAsTemplate'])->whereNumber('id')->name('outreach.save-template');
    Route::get('outreach/{id}/activity', [OutreachWebController::class, 'activity'])->whereNumber('id')->name('outreach.activity');
    Route::put('outreach/{id}/channel-inbox/{channel}', [OutreachWebController::class, 'updateChannelInbox'])->whereNumber('id')->name('outreach.channel-inbox');
    Route::delete('outreach/{id}', [OutreachWebController::class, 'destroy'])->whereNumber('id')->name('outreach.destroy');

    Route::get('inbox', [UnifiedInboxWebController::class, 'index'])->name('inbox');
    Route::post('inbox/nurture/{leadId}/resume', [UnifiedInboxWebController::class, 'resumeNurture'])->whereNumber('leadId')->name('inbox.nurture.resume');
    Route::get('inbox/{platform}', [UnifiedInboxWebController::class, 'platform'])->where('platform', $enabledInboxPlatforms)->name('inbox.platform');
    Route::get('inbox/{platform}/{id}', [UnifiedInboxWebController::class, 'show'])->where('platform', $enabledInboxPlatforms)->whereNumber('id')->name('inbox.show');
    Route::get('inbox/{platform}/{id}/poll', [UnifiedInboxWebController::class, 'poll'])->where('platform', $enabledInboxPlatforms)->whereNumber('id')->name('inbox.poll');
    Route::get('inbox/{platform}/{id}/messages', [UnifiedInboxWebController::class, 'olderMessages'])->where('platform', $enabledInboxPlatforms)->whereNumber('id')->name('inbox.messages');
    Route::post('inbox/{platform}/{id}/send', [UnifiedInboxWebController::class, 'send'])->where('platform', $enabledInboxPlatforms)->whereNumber('id')->name('inbox.send');
    Route::post('inbox/{platform}/{id}/outcome', [UnifiedInboxWebController::class, 'markOutcome'])->where('platform', $enabledInboxPlatforms)->whereNumber('id')->name('inbox.outcome');
    Route::delete('inbox/{platform}/{id}', [UnifiedInboxWebController::class, 'destroy'])->where('platform', $enabledInboxPlatforms)->whereNumber('id')->name('inbox.destroy');
    Route::delete('inbox/{platform}/{id}/messages/{messageId}', [UnifiedInboxWebController::class, 'destroyMessage'])->where('platform', $enabledInboxPlatforms)->whereNumber('id')->whereNumber('messageId')->name('inbox.message.destroy');
    Route::get('inbox/{platform}/{id}/messages/{messageId}/attachments/{attachmentId}', [UnifiedInboxWebController::class, 'attachment'])->where('platform', $enabledInboxPlatforms)->whereNumber('id')->name('inbox.attachment');

    Route::get('conversations', [ConversationsWebController::class, 'index'])->name('conversations');
    Route::get('conversations/flows/{flowKey}', [ConversationsWebController::class, 'flow'])->name('conversations.flow');
    Route::put('conversations/flows/{flowKey}/auto-send', [ConversationsWebController::class, 'updateFlowAutoSend'])->name('conversations.flow.auto-send');
    Route::post('conversations/sync', fn () => redirect()
        ->route('conversations')
        ->with('success', 'Inbox sync is disabled. Launch outreach from Call Manager to start a conversation.'))
        ->name('conversations.sync');
    Route::delete('conversations/bulk', [ConversationsWebController::class, 'bulkDestroy'])->name('conversations.bulk-destroy');
    Route::delete('conversations/flows/{flowKey}', [ConversationsWebController::class, 'destroyFlow'])->name('conversations.flow.destroy');
    Route::delete('conversations/prospects/{callId}', [ConversationsWebController::class, 'destroyProspect'])->whereNumber('callId')->name('conversations.prospect.destroy');
    Route::get('conversations/{id}', [ConversationsWebController::class, 'show'])->name('conversations.show');
    Route::delete('conversations/{id}', [ConversationsWebController::class, 'destroy'])->whereNumber('id')->name('conversations.destroy');
    Route::post('conversations/{id}/send', [ConversationsWebController::class, 'send'])->whereNumber('id')->name('conversations.send');
    Route::post('conversations/{id}/track-call', [ConversationsWebController::class, 'trackCall'])->whereNumber('id')->name('conversations.track-call');
    Route::prefix('ai-calling')->name('ai-calling.')->middleware('entitlement:AiCalling')->group(function () {
        $c = \App\Http\Controllers\Web\AiCallingWebController::class;
        Route::get('/', [$c, 'index'])->name('index');
        Route::get('agents', [$c, 'agents'])->name('agents');
        Route::post('agents', [$c, 'storeAgent'])->name('agents.store');
        Route::put('agents/{id}', [$c, 'updateAgent'])->whereNumber('id')->name('agents.update');
        Route::post('agents/{id}/publish', [$c, 'publishAgent'])->whereNumber('id')->name('agents.publish');
        Route::delete('agents/{id}', [$c, 'destroyAgent'])->whereNumber('id')->name('agents.destroy');
        Route::get('campaigns', [$c, 'campaigns'])->name('campaigns');
        Route::post('campaigns', [$c, 'storeCampaign'])->name('campaigns.store');
        Route::post('campaigns/{id}/contacts', [$c, 'addContacts'])->whereNumber('id')->name('campaigns.contacts');
        Route::post('campaigns/{id}/status', [$c, 'setCampaignStatus'])->whereNumber('id')->name('campaigns.status');
        Route::post('campaigns/bulk-delete', [$c, 'bulkDestroyCampaigns'])->name('campaigns.bulk-destroy');
        Route::delete('campaigns/{id}', [$c, 'destroyCampaign'])->whereNumber('id')->name('campaigns.destroy');
        Route::post('campaigns/{id}/leads', [$c, 'addLeads'])->whereNumber('id')->name('campaigns.leads');
        Route::get('lead-lists', [$c, 'leadLists'])->name('lead-lists');
        Route::get('lead-lists/people', [$c, 'leadListPeople'])->name('lead-lists.people');
        Route::post('test-calls', [$c, 'testCall'])->middleware('throttle:10,1')->name('test-calls.store');
        Route::get('test-calls/active', [$c, 'activeTestCall'])->name('test-calls.active');
        Route::get('test-calls/{id}', [$c, 'testCallStatus'])->whereNumber('id')->name('test-calls.show');
        Route::post('test-calls/{id}/end', [$c, 'endTestCall'])->whereNumber('id')->name('test-calls.end');
        Route::get('credits', [$c, 'credits'])->name('credits');
        Route::get('history', [$c, 'history'])->name('history');
        Route::get('history/{id}/transcript', [$c, 'historyTranscript'])->whereNumber('id')->name('history.transcript');
        Route::get('history/{id}/recording', [$c, 'historyRecording'])->whereNumber('id')->name('history.recording');
        Route::get('appointments', [$c, 'appointments'])->name('appointments');
        Route::get('activity', [$c, 'activity'])->name('activity');
        Route::post('kill-switch', [$c, 'toggleKillSwitch'])->name('kill-switch');
        Route::post('recording', [$c, 'toggleRecording'])->name('recording');
        Route::post('call-emails', [$c, 'toggleCallEmails'])->name('call-emails');
        Route::get('numbers/free', [$c, 'freeNumbers'])->name('numbers.free');
        Route::get('numbers/search', [$c, 'searchNumbers'])->name('numbers.search');
        Route::post('numbers', [$c, 'connectNumber'])->name('numbers.connect');
        Route::post('numbers/buy', [$c, 'buyNumber'])->name('numbers.buy');
        Route::post('numbers/id-check', [$c, 'startNumberIdCheck'])->middleware('throttle:10,1')->name('numbers.id-check');
        Route::put('callback-number', [$c, 'saveCallbackNumber'])->middleware('throttle:10,1')->name('callback-number');
        Route::put('numbers/{id}/forwarding', [$c, 'forwardNumber'])->whereNumber('id')->middleware('throttle:10,1')->name('numbers.forwarding');
        Route::delete('numbers/{id}', [$c, 'destroyNumber'])->whereNumber('id')->name('numbers.destroy');
    });

    Route::get('calls/upcoming', [CallsWebController::class, 'upcomingBooked'])->name('calls.upcoming');
    Route::get('calls', [CallsWebController::class, 'index'])->name('calls');
    Route::post('calls/from-leads', [CallsWebController::class, 'storeFromLeads'])->name('calls.from-leads');
    Route::get('calls/lead-lists/{listId}/leads', [CallsWebController::class, 'listLeads'])->name('calls.list-leads');
    Route::post('calls/settings', [CallsWebController::class, 'updateSettings'])->name('calls.settings');
    Route::get('calls/{id}', [CallsWebController::class, 'show'])->whereNumber('id')->name('calls.show');
    Route::put('calls/{id}', [CallsWebController::class, 'update'])->whereNumber('id')->name('calls.update');
    Route::post('calls/{id}/link-conversation', [CallsWebController::class, 'linkConversation'])->whereNumber('id')->name('calls.link-conversation');
    Route::post('calls/{id}/launch-chat', [CallsWebController::class, 'launchChat'])->whereNumber('id')->name('calls.launch-chat');
    Route::post('calls/flows/{flowKey}/launch-chats', [CallsWebController::class, 'launchFlowChats'])->name('calls.launch-flow-chats');
    Route::post('calls/{id}/send', [CallsWebController::class, 'send'])->whereNumber('id')->name('calls.send');
    Route::post('calls/{id}/analyze', [CallsWebController::class, 'analyze'])->whereNumber('id')->name('calls.analyze');
    Route::post('calls/{id}/dismiss', [CallsWebController::class, 'dismiss'])->whereNumber('id')->name('calls.dismiss');
    Route::get('auto-responses', [AutoResponsesWebController::class, 'index'])->name('auto-responses');
    Route::post('auto-responses', [AutoResponsesWebController::class, 'store'])->name('auto-responses.store');
    Route::put('auto-responses/{id}', [AutoResponsesWebController::class, 'update'])->whereNumber('id')->name('auto-responses.update');
    Route::delete('auto-responses/{id}', [AutoResponsesWebController::class, 'destroy'])->whereNumber('id')->name('auto-responses.destroy');
    Route::post('auto-responses/{id}/toggle', [AutoResponsesWebController::class, 'toggle'])->whereNumber('id')->name('auto-responses.toggle');
    Route::get('content', [ContentWebController::class, 'index'])->name('content');
    Route::post('content', [ContentWebController::class, 'store'])->name('content.store');
    // Static sub-routes before {id} wildcard
    Route::post('content/ai/generate', [ContentWebController::class, 'generateAi'])->name('content.ai.generate');
    Route::post('content/ai/improve', [ContentWebController::class, 'improveAi'])->name('content.ai.improve');
    Route::post('content/ai/rewrite', [ContentWebController::class, 'rewriteAi'])->name('content.ai.rewrite');
    Route::post('content/ai/generate-image', [ContentWebController::class, 'generateImageAi'])->name('content.ai.generate-image');
    Route::put('content/{id}', [ContentWebController::class, 'update'])->name('content.update');
    Route::delete('content/{id}', [ContentWebController::class, 'destroy'])->name('content.destroy');
    Route::post('content/bulk-delete', [ContentWebController::class, 'bulkDestroy'])->name('content.bulk-destroy');
    Route::post('content/{id}/duplicate', [ContentWebController::class, 'duplicate'])->whereNumber('id')->name('content.duplicate');
    Route::post('content/{id}/publish', [ContentWebController::class, 'publish'])->name('content.publish');
    Route::post('content/{id}/schedule', [ContentWebController::class, 'schedule'])->name('content.schedule');
    Route::get('team', [TeamWebController::class, 'index'])->name('team');
    Route::post('team/invite', [TeamWebController::class, 'invite'])->name('team.invite');
    Route::put('team/members/{id}', [TeamWebController::class, 'updateMember'])->whereNumber('id')->name('team.members.update');
    Route::delete('team/members/{id}', [TeamWebController::class, 'removeMember'])->whereNumber('id')->name('team.members.remove');
    Route::delete('team/invites/{id}', [TeamWebController::class, 'revokeInvite'])->whereNumber('id')->name('team.invites.revoke');
    Route::post('team/invites/{id}/resend', [TeamWebController::class, 'resendInvite'])->whereNumber('id')->name('team.invites.resend');
    Route::post('team/switch/{orgId}', [TeamWebController::class, 'switchOrganization'])->whereNumber('orgId')->name('team.switch');
    Route::post('team/accept/{token}', [TeamWebController::class, 'acceptInvite'])->name('team.accept');
    Route::get('analytics', [AnalyticsWebController::class, 'index'])->name('analytics');
    Route::get('calendar', [CalendarWebController::class, 'index'])->name('calendar');
    Route::patch('calendar/events/{type}/{id}', [CalendarWebController::class, 'reschedule'])
        ->whereIn('type', ['call', 'call_send', 'content', 'reminder'])
        ->whereNumber('id')
        ->name('calendar.events.reschedule');
    Route::get('integrations', [IntegrationWebController::class, 'index'])->name('integrations');
    Route::post('integrations/unipile/hosted-auth', [IntegrationWebController::class, 'startUnipileHostedAuth'])->name('integrations.unipile.hosted-auth');
    Route::post('integrations/channels/{channel}/connect', [IntegrationWebController::class, 'startChannelHostedAuth'])->where('channel', $enabledIntegrationChannels)->name('integrations.channels.connect');
    Route::delete('integrations/channels/{channel}/disconnect', [IntegrationWebController::class, 'disconnectChannel'])->where('channel', $enabledIntegrationChannels)->name('integrations.channels.disconnect');
    Route::post('integrations/unipile/cookie', [IntegrationWebController::class, 'connectUnipileCookie'])->name('integrations.unipile.cookie');
    Route::post('integrations/unipile/verify', [IntegrationWebController::class, 'verifyUnipile'])->name('integrations.unipile.verify');
    Route::delete('integrations/unipile/{id}', [IntegrationWebController::class, 'disconnectUnipile'])->whereNumber('id')->name('integrations.unipile.disconnect');
    Route::post('integrations/esp', [IntegrationWebController::class, 'storeEsp'])->name('integrations.esp.store');
    Route::post('integrations/esp/{id}/toggle', [IntegrationWebController::class, 'toggleEsp'])->whereNumber('id')->name('integrations.esp.toggle');
    Route::delete('integrations/esp/{id}', [IntegrationWebController::class, 'destroyEsp'])->whereNumber('id')->name('integrations.esp.destroy');
});

require __DIR__.'/admin.php';

require __DIR__.'/settings.php';
