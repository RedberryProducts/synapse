<?php

/*
| Targeting uses data-testid (`@name`); content is still asserted as real text,
| scoped to the element it belongs to. See AGENTS.md → Browser tests.
|
| Every agent here is faked, so nothing reaches a provider: no API spend, no
| flakiness, and the assertions are about Synapse rather than about a model.
*/

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Ai\Gateway\StepResponse;
use Laravel\Ai\Responses\Data\FinishReason;
use Laravel\Ai\Responses\Data\Meta;
use Laravel\Ai\Responses\Data\TextUsage;
use Laravel\Ai\Responses\Data\ToolCall;
use Laravel\Ai\Responses\Data\ToolResult;
use Laravel\Ai\Responses\TextResponse;
use Redberry\Synapse\Models\SynapseConversation;
use Redberry\Synapse\Models\SynapseMessage;
use Redberry\Synapse\Tests\Fixtures\ApprovalResumeAgent;
use Redberry\Synapse\Tests\Fixtures\ApprovalSearchTool;
use Redberry\Synapse\Tests\Fixtures\InterruptedAnswerAgent;
use Redberry\Synapse\Tests\Fixtures\StepSequenceAgent;
use Redberry\Synapse\Tests\Fixtures\StringableResultTool;
use Redberry\Synapse\Tests\Fixtures\StructuredFailoverAgent;
use Workbench\App\Agents\ExtractorAgent;
use Workbench\App\Agents\FlakyToolAgent;
use Workbench\App\Agents\SlowToolAgent;
use Workbench\App\Agents\SupportAgent;
use Workbench\App\Agents\WeatherAgent;
use Workbench\App\Tools\BrokenLedgerTool;

beforeEach(function () {
    config(['synapse.discovery.paths' => [dirname(__DIR__, 2).'/workbench/app/Agents']]);
});

it('continues from the visible partial answer after reopening a failed turn', function () {
    fakeAgent(SupportAgent::class);
    app()->instance(SupportAgent::class, new InterruptedAnswerAgent);
    $page = visit('/synapse/playground/workbench.app.agents.support-agent');
    $page->type('@composer-input', 'Find a hoodie')->click('Send')
        ->assertSee('The hoodie stock is')
        ->assertSee('Answer interrupted');
    $page->refresh()->assertSee('The hoodie stock is');
    $page->type('@composer-input', 'Continue')->click('Send')
        ->assertSee('Continuing: The hoodie stock is')
        ->assertNoJavaScriptErrors();
});

it('keeps successful tool cards truthful across structured provider failover', function () {
    fakeAgent(StructuredFailoverAgent::class, StructuredFailoverAgent::responses());
    app()->instance(ExtractorAgent::class, new StructuredFailoverAgent);
    $page = visit('/synapse/playground/workbench.app.agents.extractor-agent');
    $page->type('@composer-input', 'Find Ada')->click('Send')
        ->assertSee('Failed over from openai')
        ->assertSee('Ada')
        ->assertCount('@tool-card', 2)
        ->assertCount('[data-testid="tool-card"][data-tool-status="success"]', 2)
        ->click('[aria-label="SearchProductsTool tool call"] >> nth=0')
        ->assertSeeIn('@tool-result', 'Sony WH-1000')
        ->assertSeeIn('[data-testid="tool-card"] >> nth=0', 'ms')
        ->assertNoJavaScriptErrors();
    $page->refresh()
        ->assertPresent('@tool-card')
        ->assertCount('@tool-card', 2)
        ->assertCount('[data-testid="tool-card"][data-tool-status="success"]', 2)
        ->assertSee('Failed over from openai')
        ->assertSee('Ada')
        ->click('[aria-label="SearchProductsTool tool call"] >> nth=0')
        ->assertSeeIn('@tool-result', 'Sony WH-1000')
        ->assertSeeIn('[data-testid="tool-card"] >> nth=0', 'ms');
});

it('shows the hero state before the first message', function () {
    visit('/synapse/playground/workbench.app.agents.support-agent')
        ->assertPresent('@chat-empty')
        ->assertSeeIn('@chat-empty', 'Explore, test, and debug your AI agents')
        ->assertPresent('@chat-composer')
        ->assertNoJavaScriptErrors();
});

it('sends a message and renders the streamed answer', function () {
    fakeAgent(SupportAgent::class, ['Returns are accepted within thirty days.']);

    $page = visit('/synapse/playground/workbench.app.agents.support-agent');

    $page->type('@composer-input', 'What is your return policy?')
        ->click('Send');

    $page->assertSeeIn('@message-user', 'What is your return policy?')
        ->assertSeeIn('@message-assistant', 'Returns are accepted within thirty days.')
        ->assertMissing('@chat-empty')
        ->assertNoJavaScriptErrors();
});

it('shows a loading indicator before the first stream event arrives', function () {
    $page = visit('/synapse/playground/workbench.app.agents.support-agent');

    $page->script(<<<'JS'
        (() => {
            window.fetch = () => new Promise(() => {});
        })()
    JS);

    $page->type('@composer-input', 'Hello?')->click('Send');

    $page->assertSeeIn('@message-user', 'Hello?')
        ->assertPresent('@message-assistant-loading')
        ->assertSeeIn('@message-assistant-loading', 'Loading...')
        ->assertNoJavaScriptErrors();
});

it('replaces the loading indicator without duplicating the assistant message', function () {
    fakeAgent(SupportAgent::class, ['Returns are accepted within thirty days.']);

    $page = visit('/synapse/playground/workbench.app.agents.support-agent');

    $page->type('@composer-input', 'What is your return policy?')
        ->click('Send');

    $page->assertSeeIn('@message-assistant', 'Returns are accepted within thirty days.')
        ->assertMissing('@message-assistant-loading')
        ->assertNoJavaScriptErrors();

    expect($page->script("document.querySelectorAll('[data-testid=message-assistant]').length"))->toBe(1);
});

it('clears the loading indicator when the request fails before streaming starts', function () {
    $page = visit('/synapse/playground/workbench.app.agents.support-agent');

    $page->script(<<<'JS'
        (() => {
            window.fetch = () => Promise.reject(new Error('Network unavailable.'));
        })()
    JS);

    $page->type('@composer-input', 'Hello?')->click('Send');

    $page->assertPresent('@error-card')
        ->assertSeeIn('@error-card', 'Network unavailable.')
        ->assertMissing('@message-assistant-loading')
        ->assertNoJavaScriptErrors();
});

it('preserves reasoning when a later stream event clears the loading placeholder', function (array $event) {
    fakeAgent(SupportAgent::class, ['Unused fallback.']);
    $page = visit('/synapse/playground/workbench.app.agents.support-agent');
    $parts = json_encode([
        ['type' => 'reasoning-start'],
        ['type' => 'reasoning-delta', 'delta' => 'First I check the catalog.'],
        ['type' => 'reasoning-end'],
        $event,
    ]);

    // Intercept transport to control which event clears the loading placeholder.
    $page->script(<<<JS
        (() => {
            const originalFetch = window.fetch;
            window.fetch = (url, options) => {
                if (!String(url).includes('/api/chat/')) return originalFetch(url, options);
                const body = {$parts}.map(part => 'data: ' + JSON.stringify(part) + '\\n\\n').join('');
                return Promise.resolve(new Response(body, { headers: { 'Content-Type': 'text/event-stream' } }));
            };
        })()
    JS);

    $page->type('@composer-input', 'Check the catalog')->click('Send');

    $page->assertPresent('@reasoning')
        ->click('Thinking')
        ->assertSeeIn('@reasoning', 'First I check the catalog.')
        ->assertMissing('@message-assistant-loading')
        ->assertNoJavaScriptErrors();
})->with([
    'tool' => [['type' => 'tool-input-available', 'toolCallId' => 'lookup', 'toolName' => 'Lookup', 'input' => []]],
    'notice' => [['type' => 'data-synapse-notice', 'data' => ['message' => 'Retrying.']]],
    'error' => [['type' => 'error', 'errorText' => 'Provider failed.']],
    'provider tool' => [[
        'type' => 'data-provider-tool',
        'data' => ['item_id' => 'lookup', 'type' => 'web_search', 'status' => 'completed', 'data' => []],
    ]],
]);

it('shows per-message and conversation token counts', function () {
    fakeAgent(SupportAgent::class, [
        new TextResponse(
            'Counted.',
            new TextUsage(inputTokens: 142, outputTokens: 89),
            new Meta('openai', 'gpt-5.6-luna'),
        ),
    ]);

    $page = visit('/synapse/playground/workbench.app.agents.support-agent');

    $page->type('@composer-input', 'Count my tokens')->click('Send');

    $page->assertSeeIn('@message-meta', 'Input: 142')
        ->assertSeeIn('@message-meta', 'Output: 89')
        ->assertSeeIn('@message-meta', 'Total: 231')
        ->assertSeeIn('@conversation-tokens', 'Total 231');
});

it('restores the thread on a refresh', function () {
    fakeAgent(SupportAgent::class, ['Thirty days.']);

    $page = visit('/synapse/playground/workbench.app.agents.support-agent');
    $page->type('@composer-input', 'What is your return policy?')->click('Send');
    $page->assertSeeIn('@message-assistant', 'Thirty days.');

    // The id the send announced is what the URL now carries; a fresh visit to
    // that URL is exactly what a refresh does.
    $conversationId = SynapseConversation::query()->sole()->id;

    visit("/synapse/playground/workbench.app.agents.support-agent?c={$conversationId}")
        ->assertSeeIn('@message-user', 'What is your return policy?')
        ->assertSeeIn('@message-assistant', 'Thirty days.')
        ->assertNoJavaScriptErrors();
});

it('marks a stateless agent and leaves a conversational one unmarked', function () {
    visit('/synapse/playground/workbench.app.agents.weather-agent')
        ->assertPresent('@stateless-notice')
        ->assertSeeIn('@stateless-notice', 'each message is sent independently');

    visit('/synapse/playground/workbench.app.agents.support-agent')
        ->assertMissing('@stateless-notice');
});

it('keeps answering a stateless agent across turns', function () {
    fakeAgent(WeatherAgent::class, ['Sunny in Tbilisi.', 'Sunny again tomorrow.']);

    $page = visit('/synapse/playground/workbench.app.agents.weather-agent');

    $page->type('@composer-input', 'Weather in Tbilisi?')->click('Send');
    $page->assertSeeIn('@chat-thread', 'Sunny in Tbilisi.');

    $page->type('@composer-input', 'And tomorrow?')->click('Send');
    $page->assertSeeIn('@chat-thread', 'Sunny again tomorrow.');
});

it('sends the failed message again from the error card', function () {
    $calls = 0;
    fakeAgent(FlakyToolAgent::class, function () use (&$calls) {
        return $calls++ === 0 ? throw new RuntimeException('Ledger service unavailable') : 'Entry 42 is settled.';
    });

    $page = visit('/synapse/playground/workbench.app.agents.flaky-tool-agent');
    $page->type('@composer-input', 'Look up entry 42')->click('Send');
    $page->assertPresent('@error-card')->click('[aria-label="Retry"]');

    $page->assertSeeIn('@message-assistant', 'Entry 42 is settled.')
        ->assertCount('@message-user', 2)
        ->assertNoJavaScriptErrors();
});

it('cancels a retry still loading its attachment when a new conversation starts', function () {
    Storage::fake('local');
    fakeAgent(SupportAgent::class, fn () => throw new RuntimeException('Provider unavailable.'));
    test()->post('/synapse/api/chat/workbench.app.agents.support-agent/send', [
        'message' => 'What is in this picture?',
        'attachments' => [UploadedFile::fake()->image('sky.png')],
    ])->streamedContent();

    $page = visit('/synapse/playground/workbench.app.agents.support-agent?c='.SynapseConversation::sole()->id);
    $page->assertPresent('@error-card');
    // Hold the attachment download long enough to leave mid-retry.
    $page->script(<<<'JS'
        (() => {
            const originalFetch = window.fetch;
            window.fetch = (url, options) => {
                if (!String(url).includes('/api/attachments/')) return originalFetch(url, options);
                return new Promise((resolve) => setTimeout(resolve, 1000)).then(() => originalFetch(url, options));
            };
        })()
    JS);

    $page->click('[aria-label="Retry"]');
    $page->click('[aria-label="Conversation actions"]');
    $page->click('New conversation');
    $page->wait(2);

    $page->assertPresent('@chat-empty')->assertNoJavaScriptErrors();
    expect($page->script('location.search'))->toBe('')
        ->and(SynapseMessage::query()->where('role', 'user')->count())->toBe(1);
});

it('cancels a retry still loading its attachment when switching saved conversations', function () {
    Storage::fake('local');
    fakeAgent(SupportAgent::class, fn (string $prompt) => str_contains($prompt, 'picture')
        ? throw new RuntimeException('Provider unavailable.')
        : 'Saved answer.');

    $failed = test()->post('/synapse/api/chat/workbench.app.agents.support-agent/send', [
        'message' => 'What is in this picture?',
        'attachments' => [UploadedFile::fake()->image('sky.png')],
    ]);
    $failedId = chatConversationId($failed);
    $otherId = chatConversationId(sendMessage('workbench.app.agents.support-agent', 'Check order 99'));

    $page = visit("/synapse/playground/workbench.app.agents.support-agent?c={$failedId}");
    $page->assertPresent('@error-card')->assertSeeIn('@sidebar-conversations', 'Check order 99');
    $page->script(<<<'JS'
        (() => {
            const originalFetch = window.fetch;
            window.fetch = (url, options) => {
                if (!String(url).includes('/api/attachments/')) return originalFetch(url, options);
                return new Promise((resolve) => setTimeout(resolve, 1000)).then(() => originalFetch(url, options));
            };
        })()
    JS);

    $page->click('[aria-label="Retry"]');
    $page->click("a[href$=\"?c={$otherId}\"]");
    $page->wait(2);

    $page->assertSeeIn('@message-assistant', 'Saved answer.')
        ->assertMissing('@error-card')
        ->assertNoJavaScriptErrors();
    expect($page->script('location.search'))->toBe("?c={$otherId}")
        ->and(SynapseMessage::query()->where('conversation_id', $failedId)->where('role', 'user')->count())->toBe(1);
});

it('disables the composer while a retry is loading its attachment', function () {
    Storage::fake('local');
    fakeAgent(SupportAgent::class, fn () => throw new RuntimeException('Provider unavailable.'));
    test()->post('/synapse/api/chat/workbench.app.agents.support-agent/send', [
        'message' => 'What is in this picture?',
        'attachments' => [UploadedFile::fake()->image('sky.png')],
    ])->streamedContent();

    $page = visit('/synapse/playground/workbench.app.agents.support-agent?c='.SynapseConversation::sole()->id);
    $page->assertPresent('@error-card');
    // Keep the attachment download open so the composer can be checked while it runs.
    $page->script(<<<'JS'
        (() => {
            const originalFetch = window.fetch;
            window.fetch = (url, options) => {
                if (!String(url).includes('/api/attachments/')) return originalFetch(url, options);
                return new Promise(() => {});
            };
        })()
    JS);

    $page->click('[aria-label="Retry"]');
    $page->type('@composer-input', 'Draft message');

    expect($page->script("document.querySelector('[aria-label=\"Send message\"]').disabled"))->toBeTrue();
    $page->keys('@composer-input', 'Enter');
    expect($page->script("document.querySelector('[data-testid=composer-input]').value"))->toBe('Draft message');
    $page->assertNoJavaScriptErrors();
});

it('keeps an attachment download error next to the original message', function () {
    Storage::fake('local');
    fakeAgent(SupportAgent::class, fn (string $prompt) => str_contains($prompt, 'picture')
        ? throw new RuntimeException('Provider unavailable.')
        : 'Follow-up answer.');

    $first = test()->post('/synapse/api/chat/workbench.app.agents.support-agent/send', [
        'message' => 'What is in this picture?',
        'attachments' => [UploadedFile::fake()->image('sky.png')],
    ]);
    $conversationId = chatConversationId($first);
    sendMessage('workbench.app.agents.support-agent', 'Follow-up question', $conversationId);

    $page = visit("/synapse/playground/workbench.app.agents.support-agent?c={$conversationId}");
    $page->assertPresent('@error-card')->assertSeeIn('@message-assistant', 'Follow-up answer.');

    // Fail the first attachment load, then let the retry from that error card succeed.
    $page->script(<<<'JS'
        (() => {
            const originalFetch = window.fetch;
            let attachmentCalls = 0;
            window.fetch = (url, options) => {
                if (String(url).includes('/api/attachments/')) {
                    if (attachmentCalls++ === 0) {
                        return Promise.resolve(new Response(null, { status: 500 }));
                    }

                    return originalFetch(url, options);
                }

                if (String(url).includes('/api/chat/')) {
                    const body = options?.body instanceof FormData
                        ? { message: options.body.get('message'), files: options.body.getAll('attachments[]').map((file) => file.name) }
                        : JSON.parse(options?.body ?? '{}');
                    window.retried = body;

                    return Promise.resolve(new Response(
                        'data: {"type":"text-delta","id":"one","delta":"Retried picture."}\n\ndata: {"type":"data-synapse-end","data":{}}\n\ndata: [DONE]\n\n',
                        { headers: { 'Content-Type': 'text/event-stream' } },
                    ));
                }

                return originalFetch(url, options);
            };
        })()
    JS);

    $page->click('[aria-label="Retry"]');
    $page->assertCount('@error-card', 2)
        ->assertSeeIn('[data-testid=error-card] >> nth=1', 'Could not load the attachment "sky.png" to retry (500).');

    $page->click('[data-testid=error-card] >> nth=1 >> [aria-label="Retry"]');
    $page->assertSeeIn('[data-testid=message-assistant] >> nth=1', 'Retried picture.')
        ->assertNoJavaScriptErrors();
    expect($page->script('window.retried'))->toBe([
        'message' => 'What is in this picture?',
        'files' => ['sky.png'],
    ]);
});

it('explains a failure inline and keeps the playground usable', function () {
    fakeAgent(FlakyToolAgent::class, [
        fn () => throw new RuntimeException('Ledger service unavailable'),
    ]);

    $page = visit('/synapse/playground/workbench.app.agents.flaky-tool-agent');

    $page->type('@composer-input', 'Look up entry 42')->click('Send');

    $page->assertPresent('@error-card')
        ->assertSeeIn('@error-card', 'Ledger service unavailable')
        ->assertSeeIn('@error-card', 'RuntimeException')
        // The trace is available but out of the way until asked for.
        ->assertMissing('@stack-trace')
        ->assertPresent('@chat-composer');

    $page->click('Stack trace');

    $page->assertPresent('@stack-trace')
        ->assertSeeIn('@stack-trace', 'ChatTest.php')
        ->assertNoJavaScriptErrors();
});

it('shows a tool call as a card and expands it', function () {
    fakeAgent(SupportAgent::class, [
        new ToolCall(id: 'call_1', name: 'SearchProductsTool', arguments: ['query' => 'hoodie']),
        'Found three matches.',
    ]);

    $page = visit('/synapse/playground/workbench.app.agents.support-agent');

    $page->type('@composer-input', 'Find me a hoodie')->click('Send');

    $page->assertPresent('@tool-card')
        ->assertSeeIn('@tool-card', 'SearchProductsTool')
        // Collapsed by default so a chain of calls stays readable.
        ->assertMissing('@tool-arguments');

    $page->click('[aria-label="SearchProductsTool tool call"]');

    $page->assertSeeIn('@tool-arguments', 'hoodie')
        ->assertSeeIn('@tool-result', 'Sony WH-1000')
        ->assertNoJavaScriptErrors();
});

it('renders a tool card and its answer in the order they happened', function () {
    fakeAgent(SupportAgent::class, [
        new ToolCall(id: 'call_1', name: 'SearchProductsTool', arguments: ['query' => 'hoodie']),
        'Found three matches.',
    ]);

    $page = visit('/synapse/playground/workbench.app.agents.support-agent');

    $page->type('@composer-input', 'Find me a hoodie')->click('Send');
    $page->assertSeeIn('@message-assistant', 'Found three matches.');

    // The call happened before the answer, so its card sits above it.
    $order = $page->script(
        "Array.from(document.querySelectorAll('[data-testid=tool-card],[data-testid=message-assistant]'))
            .map(el => el.dataset.testid)"
    );

    expect($order)->toBe(['tool-card', 'message-assistant']);
});

it('says so when the runtime cannot stream', function () {
    // The driver runs Laravel in-process on the CLI SAPI, so this harness is
    // itself a non-streaming runtime because the test harness buffers responses.
    // That makes the notice always visible here, which is exactly the state a
    // developer on such a runtime sees, and it is the truth: nothing on this
    // page will arrive incrementally.
    $page = visit('/synapse/playground/workbench.app.agents.support-agent');

    $page->assertPresent('@streaming-notice')
        ->assertSeeIn('@streaming-notice', 'replies appear all at once')
        ->assertNoJavaScriptErrors();

    $page->click('System')->click('Dark');

    expect($page->script('document.documentElement.className'))->toContain('dark');

    $page->assertPresent('@streaming-notice')->assertNoJavaScriptErrors();
});

it('resolves a slow tool without leaving the card behind', function () {
    // The `pending` window itself is not assertable here: the browser driver
    // runs Laravel in-process and collects the whole response with
    // `ob_start()` / `ob_get_clean()`, so every SSE part reaches the page in one
    // chunk no matter how long the tool takes. What this does cover is that a
    // multi-second tool still lands as a resolved card with its answer below —
    // see StreamFlushTest for the flush decision, and AGENTS.md for how to watch
    // the amber state by hand.
    fakeAgent(SlowToolAgent::class, [
        new ToolCall(id: 'call_1', name: 'SlowTool', arguments: ['seconds' => 1]),
        'Forty-two rows.',
    ]);

    $page = visit('/synapse/playground/workbench.app.agents.slow-tool-agent');

    $page->type('@composer-input', 'Query the analytics service')->click('Send');

    $page->assertPresent('[data-tool-status=success]')
        ->assertSeeIn('@tool-card', 'SlowTool')
        ->assertSeeIn('@message-assistant', 'Forty-two rows.')
        ->assertNoJavaScriptErrors();
});

it('keeps a developer tool failure visible after reopening the conversation', function () {
    fakeAgent(FlakyToolAgent::class, [
        new ToolCall(id: 'call_1', name: 'BrokenLedgerTool', arguments: ['entry' => '42']),
        'The ledger is unavailable.',
    ]);

    $page = visit('/synapse/playground/workbench.app.agents.flaky-tool-agent');

    $page->type('@composer-input', 'Look up entry 42')->click('Send');

    $page->assertPresent('[data-tool-status=error]')
        ->click('[aria-label="BrokenLedgerTool tool call"]')
        ->assertSeeIn('@tool-card', 'Ledger service unavailable')
        ->assertNoJavaScriptErrors();
    if (sdkRecoversToolFailures()) {
        $page->assertSeeIn('@message-assistant', 'The ledger is unavailable.')
            ->assertMissing('@error-card');
    } else {
        $page->assertSeeIn('@error-card', 'Ledger service unavailable');
    }
    $page->refresh()->assertPresent('[data-tool-status=error]')
        ->click('[aria-label="BrokenLedgerTool tool call"]')
        ->assertSeeIn('@tool-card', 'Ledger service unavailable');
});

it('renders one timed card for a stringable tool result', function () {
    app()->instance(SupportAgent::class, (new SupportAgent)->withTools([new StringableResultTool]));
    fakeAgent(SupportAgent::class, [new ToolCall('stringable-call', 'StringableResultTool', []), 'Done.']);

    $page = visit('/synapse/playground/workbench.app.agents.support-agent');
    $page->type('@composer-input', 'Check stock')->click('Send');
    $page->assertSee('Done.')
        ->click('[aria-label="StringableResultTool tool call"]')
        ->assertSeeIn('@tool-card', 'Hoodie stock: 12.')
        ->assertSeeIn('@tool-card', 'ms');
    expect($page->script("document.querySelectorAll('[data-testid=tool-card]').length"))->toBe(1);

    $id = SynapseConversation::sole()->id;
    $reopened = visit("/synapse/playground/workbench.app.agents.support-agent?c={$id}");
    $reopened->assertPresent('@tool-card')
        ->click('[aria-label="StringableResultTool tool call"]')
        ->assertSeeIn('@tool-card', 'Hoodie stock: 12.')
        ->assertSeeIn('@tool-card', 'ms')
        ->assertNoJavaScriptErrors();
    expect($reopened->script("document.querySelectorAll('[data-testid=tool-card]').length"))->toBe(1);
});

it('restores tool cards on a refresh', function () {
    fakeAgent(SupportAgent::class, [
        new ToolCall(id: 'call_1', name: 'SearchProductsTool', arguments: ['query' => 'hoodie']),
        'Found three matches.',
    ]);

    $page = visit('/synapse/playground/workbench.app.agents.support-agent');
    $page->type('@composer-input', 'Find me a hoodie')->click('Send');
    $page->assertPresent('@tool-card');

    $conversationId = SynapseConversation::query()->sole()->id;

    $reopened = visit("/synapse/playground/workbench.app.agents.support-agent?c={$conversationId}");

    $reopened->assertSeeIn('@tool-card', 'SearchProductsTool')
        ->assertSeeIn('@message-assistant', 'Found three matches.');

    $reopened->click('[aria-label="SearchProductsTool tool call"]');

    $reopened->assertSeeIn('@tool-result', 'Sony WH-1000')->assertNoJavaScriptErrors();
});

it('clears the thread when you switch agents', function () {
    fakeAgent(SupportAgent::class, ['Returns are accepted within thirty days.']);

    $page = visit('/synapse/playground/workbench.app.agents.support-agent');

    $page->type('@composer-input', 'What is your return policy?')->click('Send');
    $page->assertSeeIn('@message-assistant', 'Returns are accepted within thirty days.');

    // One agent's conversation must never appear under another agent's name.
    // Targeted by href: the sidebar uppercases its labels in CSS, so the
    // rendered text and the DOM text disagree.
    $page->click('a[href$="workbench.app.agents.weather-agent"]');

    $page->assertPresent('@chat-empty')
        ->assertMissing('@message-assistant')
        ->assertMissing('@conversation-tokens')
        ->assertNoJavaScriptErrors();
});

it('keeps the live thread when the conversation id lands in the url', function () {
    // The server announces the id mid-stream and the page puts it in the URL.
    // If that were treated as "load this conversation", the fetch would replace
    // the in-flight thread with whatever happened to be stored at that moment.
    fakeAgent(SupportAgent::class, [
        new ToolCall(id: 'call_1', name: 'SearchProductsTool', arguments: ['query' => 'hoodie']),
        'Found three matches.',
    ]);

    $page = visit('/synapse/playground/workbench.app.agents.support-agent');

    $page->type('@composer-input', 'Find me a hoodie')->click('Send');

    $page->assertSeeIn('@message-assistant', 'Found three matches.')
        ->assertPresent('@tool-card')
        ->assertPresent('@message-meta')
        ->assertNoJavaScriptErrors();
});

it('leaves the composer one line tall on an empty playground', function () {
    $page = visit('/synapse/playground/workbench.app.agents.support-agent');

    $page->assertPresent('@chat-empty');

    $height = $page->script(
        "document.querySelector('[data-testid=composer-input]').getBoundingClientRect().height"
    );

    expect($height)->toBeLessThan(60);
});

/*
| Attach a file the way the browser would.
|
| Playwright refuses local paths when the client is not local, so the file is
| constructed in the page and handed to the same input the picker drives — or,
| with `drop: true`, dropped onto the composer.
|
| These tests stop at the composer on purpose. The browser harness cannot send a
| file to the app at all: it parses only `application/x-www-form-urlencoded`
| bodies and passes an empty files array to `Request::create()` (a `@TODO` in
| pest-plugin-browser's LaravelHttpServer). Everything past the chip — upload,
| storage, rehydration into the next turn, serving the file back — is covered by
| tests/Feature/Chat/AttachmentTest.php against a real multipart request.
*/
function attachFile(object $page, bool $drop = false): void
{
    $mode = $drop ? 'true' : 'false';

    $page->script(<<<JS
        (() => {
            const file = new File([new Uint8Array([137, 80, 78, 71])], 'sky.png', { type: 'image/png' });
            const transfer = new DataTransfer();
            transfer.items.add(file);

            if ({$mode}) {
                const composer = document.querySelector('[data-testid=chat-composer]');
                composer.dispatchEvent(new DragEvent('dragenter', { bubbles: true, dataTransfer: transfer }));
                composer.dispatchEvent(new DragEvent('drop', { bubbles: true, dataTransfer: transfer }));

                return;
            }

            const input = document.querySelector('input[type=file]');
            input.files = transfer.files;
            input.dispatchEvent(new Event('change', { bubbles: true }));
        })()
    JS);
}

it('attaches a file from the picker and lets you remove it', function () {
    $page = visit('/synapse/playground/workbench.app.agents.vision-agent');

    attachFile($page);

    $page->assertSeeIn('@file-chip', 'sky.png');

    $page->click('[aria-label="Remove sky.png"]');

    $page->assertMissing('@file-chip')->assertNoJavaScriptErrors();
});

it('accepts a file dropped onto the composer', function () {
    $page = visit('/synapse/playground/workbench.app.agents.vision-agent');

    attachFile($page, drop: true);

    $page->assertSeeIn('@file-chip', 'sky.png')->assertNoJavaScriptErrors();
});

it('offers the agent model plus its provider tiers', function () {
    config([
        'ai.providers.openai.models.text.cheapest' => 'test-cheapest-model',
        'ai.providers.openai.models.text.smartest' => 'test-smartest-model',
    ]);

    $page = visit('/synapse/playground/workbench.app.agents.support-agent');

    $page->assertSeeIn('@model-selector', 'gpt-5.6-luna');

    $page->click('[aria-label="Model: gpt-5.6-luna"]');

    $page->assertSee('agent default')
        ->assertSee('cheapest')
        ->assertSee('smartest')
        ->assertNoJavaScriptErrors();
});

it('names the model on a message that overrode it', function () {
    fakeAgent(SupportAgent::class, ['Answered elsewhere.']);

    $page = visit('/synapse/playground/workbench.app.agents.support-agent');

    $page->click('[aria-label="Model: gpt-5.6-luna"]');
    $page->click('smartest');

    $page->type('@composer-input', 'Try the smart one')->click('Send');

    // A replayed conversation must never let an override read as the agent's
    // own configuration.
    $page->assertSeeIn('@message-meta', 'on ')->assertNoJavaScriptErrors();
});

it('renders a structured agent as a json card', function () {
    fakeAgent(ExtractorAgent::class, [
        ['name' => 'Ada Lovelace', 'email' => 'ada@example.com'],
    ]);

    $page = visit('/synapse/playground/workbench.app.agents.extractor-agent');

    $page->type('@composer-input', 'Ada Lovelace, ada@example.com')->click('Send');

    $page->assertPresent('@structured-card')
        ->assertSeeIn('@structured-output', 'Ada Lovelace')
        ->assertNoJavaScriptErrors();
});

it('starts a fresh thread from the conversation menu', function () {
    fakeAgent(SupportAgent::class, ['An answer.']);

    $page = visit('/synapse/playground/workbench.app.agents.support-agent');

    $page->type('@composer-input', 'A question')->click('Send');
    $page->assertSeeIn('@message-assistant', 'An answer.');

    $page->click('[aria-label="Conversation actions"]');
    $page->click('New conversation');

    $page->assertPresent('@chat-empty')
        ->assertMissing('@message-assistant')
        ->assertNoJavaScriptErrors();
});

it('clears a conversation and its stored rows', function () {
    fakeAgent(SupportAgent::class, ['An answer.']);

    $page = visit('/synapse/playground/workbench.app.agents.support-agent');

    $page->type('@composer-input', 'A question')->click('Send');
    $page->assertSeeIn('@message-assistant', 'An answer.');

    $page->click('[aria-label="Conversation actions"]');
    $page->click('Clear conversation');

    $page->assertPresent('@chat-empty');

    expect(SynapseConversation::query()->count())->toBe(0);
});

it('renders the conversation in both themes', function () {
    // A closure rather than a list: this test sends once per theme, and a list
    // would run out after the first.
    fakeAgent(SupportAgent::class, fn (): string => 'An answer in any theme.');

    foreach (['Light', 'Dark'] as $theme) {
        $page = visit('/synapse/playground/workbench.app.agents.support-agent');

        // The switcher's trigger is labelled with the current theme; a fresh
        // context always starts on System.
        $page->click('System')->click($theme);

        $page->type('@composer-input', 'A question')->click('Send');

        $page->assertSeeIn('@message-assistant', 'An answer in any theme.')
            ->assertNoJavaScriptErrors();
    }
});

it('preserves interleaved text and tool steps after reloading the thread', function () {
    fakeAgent(SupportAgent::class);
    app()->instance(SupportAgent::class, new StepSequenceAgent([
        new StepResponse('First I search hoodies.', [new ToolCall('hoodie', 'SearchProductsTool', ['query' => 'hoodie'])], FinishReason::ToolCalls, new TextUsage(100, 20, cacheReadInputTokens: 30, reasoningTokens: 5), new Meta('openai', 'test')),
        new StepResponse('Now I search scarves.', [new ToolCall('scarf', 'SearchProductsTool', ['query' => 'scarf'])], FinishReason::ToolCalls, new TextUsage(100, 20, cacheReadInputTokens: 30, reasoningTokens: 5), new Meta('openai', 'test')),
        new StepResponse('Both items are available.', [], FinishReason::Stop, new TextUsage(100, 20, cacheReadInputTokens: 30, reasoningTokens: 5), new Meta('openai', 'test')),
    ]));
    $page = visit('/synapse/playground/workbench.app.agents.support-agent');
    $page->type('@composer-input', 'Find a hoodie and a scarf')->click('Send');
    $page->assertSee('Both items are available.')->assertSeeIn('@conversation-tokens', 'Total 360');
    expect($page->script("document.querySelectorAll('[data-testid=message-meta]').length"))->toBe(1);

    $expected = ['First I search hoodies.', 'SearchProductsTool', 'Now I search scarves.', 'SearchProductsTool', 'Both items are available.'];
    $types = <<<'JS'
    Array.from(document.querySelectorAll('[data-testid=tool-card],[data-testid=message-assistant]'))
        .map(el => el.dataset.testid === 'tool-card' ? 'SearchProductsTool' :
            ['First I search hoodies.', 'Now I search scarves.', 'Both items are available.'].find(text => el.textContent.includes(text)))
    JS;
    expect($page->script($types))->toBe($expected);
    $page->assertSee('First I search hoodies.')->assertSee('Now I search scarves.');

    $id = SynapseConversation::query()->sole()->id;
    $reopened = visit("/synapse/playground/workbench.app.agents.support-agent?c={$id}");
    $reopened->assertSee('Both items are available.')
        ->assertSee('First I search hoodies.')->assertSee('Now I search scarves.')
        ->assertNoJavaScriptErrors();
    expect($reopened->script($types))->toBe($expected);
    $reopened->assertSeeIn('@message-meta', 'Input: 300')->assertSeeIn('@message-meta', 'Output: 60')
        ->assertSeeIn('@message-meta', 'Reasoning: 15')->assertSeeIn('@conversation-tokens', 'Total 360');
    expect($reopened->script("document.querySelectorAll('[data-testid=message-meta]').length"))->toBe(1);
});

it('shows an approval pause without leaving the composer loading', function () {
    app()->instance(SupportAgent::class, (new SupportAgent)->withTools([new ApprovalSearchTool]));
    fakeAgent(SupportAgent::class, [new ToolCall('approval', 'ApprovalSearchTool', ['query' => 'hoodie'])]);
    $page = visit('/synapse/playground/workbench.app.agents.support-agent');
    $page->type('@composer-input', 'Search')->click('Send');
    $page->assertPresent('[data-tool-status=paused]')
        ->assertPresent('@tool-approval')
        ->assertMissing('@message-assistant-loading')
        ->assertSeeIn('@tool-approval', 'Approval required');
    $page->type('@composer-input', 'Another question');
    expect($page->script("document.querySelector('[aria-label=\"Send message\"]').disabled"))->toBeTrue();
    $id = SynapseConversation::sole()->id;
    visit("/synapse/playground/workbench.app.agents.support-agent?c={$id}")
        ->assertPresent('[data-tool-status=paused]')
        ->assertPresent('@tool-approval')
        ->assertNoJavaScriptErrors();
});

it('keeps usage visible when a tool-only turn stops', function (string $status) {
    fakeAgent(SupportAgent::class);
    $tool = $status === 'paused' ? new ApprovalSearchTool : new BrokenLedgerTool;
    $name = class_basename($tool);
    app()->instance(SupportAgent::class, (new StepSequenceAgent([
        new StepResponse('', [new ToolCall('counted-tool', $name, ['query' => 'hoodie', 'entry' => '42'])], FinishReason::ToolCalls, new TextUsage(100, 20), new Meta('openai', 'test')),
    ]))->withTools([$tool]));

    $page = visit('/synapse/playground/workbench.app.agents.support-agent');
    $page->type('@composer-input', 'Run the tool')->click('Send');
    $page->assertPresent('@message-meta')
        ->assertSeeIn('@message-meta', 'Input: 100')
        ->assertSeeIn('@message-meta', 'Output: 20')
        ->assertSeeIn('@conversation-tokens', 'Total 120')
        ->assertMissing('@message-assistant-loading');

    $id = SynapseConversation::sole()->id;
    visit("/synapse/playground/workbench.app.agents.support-agent?c={$id}")
        ->assertPresent('@message-meta')
        ->assertSeeIn('@conversation-tokens', 'Total 120');

    app()->instance(SupportAgent::class, new StepSequenceAgent([
        new StepResponse('Recovered.', [], FinishReason::Stop, new TextUsage(50, 10), new Meta('openai', 'test')),
    ]));
    if ($status === 'paused') {
        app()->instance(SupportAgent::class, new ApprovalResumeAgent([
            new ToolResult('counted-tool', $name, ['query' => 'hoodie', 'entry' => '42'], 'The user declined this action.', denied: true),
        ], 'Recovered.', new TextUsage(50, 10)));
        $page->click('Deny');
    } else {
        $page->type('@composer-input', 'Continue without tools')->click('Send');
    }
    $page->assertSee('Recovered.')
        ->assertSeeIn('@conversation-tokens', 'Total 180')
        ->assertNoJavaScriptErrors();
})->with(['paused', 'failed']);

it('reports an incomplete transport stream instead of silently completing', function () {
    $page = visit('/synapse/playground/workbench.app.agents.support-agent');
    $page->script(<<<'JS'
        (() => {
            window.fetch = async () => new Response('data: {"type":"text-start","id":"one"}\n\ndata: {"type":"text-delta","id":"one","delta":"Partial transport answer."}\n\n', {headers: {'Content-Type': 'text/event-stream'}});
        })()
    JS);
    $page->type('@composer-input', 'Hello')->click('Send');
    $page->assertPresent('@error-card')
        ->assertSeeIn('@error-card', 'The stream ended before the response was saved.')
        ->assertSeeIn('@message-assistant', 'Partial transport answer.')
        ->assertMissing('@completion-notice')
        ->assertMissing('@message-assistant-loading')
        ->assertNoJavaScriptErrors();
});

it('distinguishes unknown token breakdowns from reported zero', function (?int $count) {
    fakeAgent(SupportAgent::class, [new TextResponse('Counted.', new TextUsage(inputTokens: 100, outputTokens: 20, cacheReadInputTokens: $count, reasoningTokens: $count), new Meta('openai', 'test'))]);
    $page = visit('/synapse/playground/workbench.app.agents.support-agent');
    $page->type('@composer-input', 'Count')->click('Send');
    $page->assertPresent('@message-meta')->assertSeeIn('@message-meta', 'Total: 120');
    $title = $page->script("document.querySelector('[data-testid=message-meta]').title");
    if ($count === null) {
        expect($title)->not->toContain('Cache read:');
        $page->assertDontSee('Reasoning:');
    } else {
        expect($title)->toContain('Cache read: 0');
        $page->assertSeeIn('@message-meta', 'Reasoning: 0');
    }
    $page->assertNoJavaScriptErrors();
})->with([null, 0]);
