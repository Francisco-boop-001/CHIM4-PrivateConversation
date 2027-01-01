<?php
declare(strict_types=1);

use Chim\Managers\PluginManager\Api\ActionProvider;
use Chim\Managers\PluginManager\Api\Core\CoreService;
use Chim\Managers\PluginManager\Api\GameNotConnectedException;
use Chim\Managers\PluginManager\Api\GameService;
use Chim\Managers\PluginManager\Api\Hooks;
use Chim\Managers\PluginManager\Api\LlmService;
use Chim\Managers\PluginManager\Api\Payload\ContextSectionsPayload;
use Chim\Managers\PluginManager\Api\Payload\DialogueReplyCompletedEvent;
use Chim\Managers\PluginManager\Api\Payload\PromptMessagesPayload;
use Chim\Managers\PluginManager\Api\Payload\TurnCompletedEvent;
use Chim\Managers\PluginManager\Api\PluginContext;
use Chim\Managers\PluginManager\Api\PluginDatabase;
use Chim\Managers\PluginManager\Api\PluginRegistrar;
use Chim\Managers\PluginManager\Api\PluginStore;
use Chim\Managers\PluginManager\Api\SttService;
use Chim\Managers\PluginManager\Api\TtsService;
use Chim\Managers\PluginManager\Api\TurnKind;
use Chim\Managers\PluginManager\Api\VisionService;
use Chim\Managers\PluginManager\Api\WorkerLimits;
use Chim\Managers\PluginManager\Api\WorkerReport;
use Chim\Managers\PluginManager\ManifestReader;
use Chim\Managers\PluginManager\VersionConstraint;
use Chim\Workers\WorkerInterface;
use PHPUnit\Framework\TestCase;
use PrivateConversation\Plugin;
use PrivateConversation\SceneHooks;
use PrivateConversation\SceneManager;
use PrivateConversation\SceneStore;
use PrivateConversation\SoloReflector;
use PrivateConversation\SoloWorker;

$pluginSrc = dirname(__DIR__) . '/CHIM/Plugins/private-conversation/src';
foreach (['SceneStore.php', 'SoloReflector.php', 'SceneHooks.php', 'SceneManager.php', 'SoloWorker.php', 'Plugin.php'] as $file) {
    require_once $pluginSrc . '/' . $file;
}

final class PrivateConversationTest extends TestCase
{
    private const PLUGIN_DIR = __DIR__ . '/../CHIM/Plugins/private-conversation';

    public function testManifestAndPluginRegistrationMatchChim4Contract(): void
    {
        $manifest = (new ManifestReader())->read(self::PLUGIN_DIR);
        self::assertSame('private-conversation', $manifest->id);
        self::assertSame('0.2.0-beta.4', $manifest->version);
        self::assertSame('ingame/index.html', $manifest->ingamePage);
        self::assertSame('index.php', $manifest->page['url'] ?? null);
        self::assertSame('https://github.com/Francisco-boop-001/CHIM4-PrivateConversation', $manifest->homepage);
        self::assertSame('assets/cover.jpg', $manifest->image);
        self::assertSame(['mind-poisoning' => '^0.2.0-beta.1'], $manifest->suggests);
        $mpConstraint = VersionConstraint::parse($manifest->suggests['mind-poisoning']);
        self::assertTrue($mpConstraint->allows('0.2.0-beta.1'));
        self::assertTrue($mpConstraint->allows('0.2.0'));
        self::assertFalse($mpConstraint->allows('0.3.0'));
        self::assertArrayHasKey(SoloWorker::NAME, $manifest->workerIntervals);

        $context = new TestPluginContext();
        $registrar = new TestPluginRegistrar($context);
        (new Plugin())->register($registrar);

        self::assertSame([
            Hooks::SAVE_LOADED,
            Hooks::DIALOGUE_REQUEST_RECEIVED,
            Hooks::DIALOGUE_CONTEXT_SECTIONS,
            Hooks::DIALOGUE_PROMPT_MESSAGES,
            Hooks::DIALOGUE_REPLY_COMPLETED,
            Hooks::PLUGIN_TURN_COMPLETED,
        ], $registrar->hooks);
        self::assertSame([SoloWorker::NAME], array_keys($registrar->workers));
        self::assertArrayHasKey('availability', $registrar->services);
        self::assertSame([
            'GET status',
            'GET cast',
            'POST arm',
            'POST send',
            'POST submit',
            'POST pause',
            'POST resume',
            'POST end',
        ], array_keys($registrar->routes));
    }

    public function testSoloReflectionEndToEndUsesContextAndSpeaksOnce(): void
    {
        $now = 1000;
        $capturedMessages = null;
        $said = [];

        $context = new TestPluginContext();
        $store = new SceneStore($context->saveStore());
        $reflector = new SoloReflector($context, [
            'getNpc' => static fn (int $id): array => [
                'characterId' => $id,
                'name' => 'Lydia',
                'isDead' => false,
                'bio' => 'Sworn housecarl of Whiterun.',
                'personality' => 'Loyal and wry.',
                'speechStyle' => 'Direct Nordic phrasing.',
            ],
            'listMemories' => static fn (int $id): array => [
                ['text' => 'Carried three dragon bones up the steps.'],
            ],
            'recentSpeech' => static fn (int $id): array => [
                ['speakerName' => 'Aela', 'listenerName' => 'Lydia', 'text' => 'The watch is short tonight.'],
            ],
            'replyLanguage' => static fn (int $id): string => 'en',
            'chat' => static function (array $messages) use (&$capturedMessages): string {
                $capturedMessages = $messages;
                return "```json\n{\"line\": \"  Lydia (quietly): *sighs softly* The watch is thin again tonight.  \"}\n```";
            },
            'say' => static function (int $speakerId, string $line, array $opts) use (&$said): bool {
                $said[] = compact('speakerId', 'line', 'opts');
                return true;
            },
        ]);
        $manager = new SceneManager($context, $store, $reflector, static function () use (&$now): int { return $now; }, [
            'playthroughActive' => static fn (): bool => true,
            'playthrough' => static fn (): array => ['id' => 'pt-1', 'gamets' => 1000, 'gametm' => 0],
            'spectatorEnabled' => static fn (): bool => true,
            'nearbyActors' => self::nearbyRows([10 => 'Lydia']),
            'getNpc' => static fn (int $id): array => ['characterId' => $id, 'name' => 'Lydia', 'isDead' => false],
        ]);
        $worker = new SoloWorker($manager);

        $armed = $manager->arm(['mode' => 'solo', 'actorIds' => [10], 'includePlayer' => true, 'turnLength' => 'short']);
        self::assertTrue($armed['ok']);
        self::assertFalse($armed['scene']['includePlayer']);

        $sent = $manager->send(['text' => 'Reflect on the thin watch.']);
        self::assertTrue($sent['ok']);
        self::assertTrue($sent['queued']);
        self::assertSame([SoloWorker::NAME], $context->wakes);
        self::assertSame(1, $worker->pendingUnits());

        // Second send while pending is refused cleanly.
        $busy = $manager->send(['text' => 'Another thought.']);
        self::assertFalse($busy['ok']);
        self::assertSame('solo_busy', $busy['error']);

        $report = $worker->run(new WorkerLimits(1, 30000));
        self::assertSame(WorkerReport::DONE, $report->status());
        self::assertSame(1, $report->unitsDone);
        self::assertSame(0, $worker->pendingUnits());

        self::assertCount(1, $said);
        self::assertSame(10, $said[0]['speakerId']);
        self::assertSame('The watch is thin again tonight.', $said[0]['line']);
        self::assertSame(['voice' => true], $said[0]['opts']);
        self::assertIsArray($capturedMessages);
        self::assertStringContainsString('Carried three dragon bones', $capturedMessages[1]['content']);
        self::assertStringContainsString('Aela to Lydia: The watch is short tonight.', $capturedMessages[1]['content']);
        self::assertStringContainsString('language/locale: en', $capturedMessages[0]['content']);

        $status = $manager->status();
        self::assertSame('done', $status['pendingSolo']['status']);
        self::assertSame('The watch is thin again tonight.', $status['pendingSolo']['line']);
    }

    public function testSoloCleanLineHandlesRealLlmQuirksAndTruncatesAt500(): void
    {
        self::assertSame('Quiet night in Whiterun.', SoloReflector::cleanLine('  "Quiet night in Whiterun."  ', 'Lydia'));
        self::assertSame('Cold wind.', SoloReflector::cleanLine("```json\n{\"text\":\"Cold wind.\"}\n```", 'Lydia'));
        self::assertSame('Line one. Line two.', SoloReflector::cleanLine("Narrator: Line one.\n\nLine two.", 'Lydia'));
        self::assertSame('Still here.', SoloReflector::cleanLine('*looks at fire* Still here. *shrugs*', 'Lydia'));
        self::assertNull(SoloReflector::cleanLine('*sighs softly*', 'Lydia'));
        self::assertNull(SoloReflector::cleanLine('   ', 'Lydia'));

        $long = str_repeat('The wind howls across the plains. ', 30);
        $cleaned = SoloReflector::cleanLine($long, 'Lydia');
        self::assertNotNull($cleaned);
        self::assertLessThanOrEqual(500, mb_strlen($cleaned, 'UTF-8'));
    }

    public function testStaleSoloWorkerClaimExpiresSoSoloNeverWedges(): void
    {
        $now = 5000;
        $context = new TestPluginContext();
        $store = new SceneStore($context->saveStore());
        $manager = new SceneManager($context, $store, new SoloReflector($context), static function () use (&$now): int { return $now; }, [
            'playthroughActive' => static fn (): bool => true,
            'playthrough' => static fn (): array => ['id' => 'pt-1', 'gamets' => 1000, 'gametm' => 0],
            'nearbyActors' => self::nearbyRows([10 => 'Lydia']),
            'getNpc' => static fn (int $id): array => ['characterId' => $id, 'name' => 'Lydia', 'isDead' => false],
        ]);
        $manager->arm(['mode' => 'solo', 'actorIds' => [10]]);
        $manager->send(['text' => 'Think about the road.']);

        // Simulate a worker that claimed the unit and crashed mid-flight.
        $state = $store->load();
        $state['pendingSolo']['status'] = 'running';
        $state['pendingSolo']['claimedAt'] = $now;
        $store->save($state);

        self::assertFalse($manager->send(['text' => 'Retry now'])['ok']);

        $now += SceneManager::SOLO_CLAIM_TTL_SECONDS;
        $status = $manager->status();
        self::assertSame('failed', $status['pendingSolo']['status']);
        self::assertSame('worker_timeout', $status['pendingSolo']['error']);

        $next = $manager->send(['text' => 'Try again after timeout.']);
        self::assertTrue($next['ok']);
        self::assertTrue($next['queued']);
    }

    public function testPairAutomaticExchangeRunsFourTurnsAndStops(): void
    {
        [$context, $manager, $hooks] = $this->makeConversationRig();
        $armed = $manager->arm(['mode' => 'pair', 'actorIds' => [12, 13], 'sceneCard' => 'By the hearth.']);
        self::assertTrue($armed['ok']);
        self::assertSame(4, $armed['scene']['maxTurns']);

        $sent = $manager->send(['speakerCharacterId' => 12, 'listenerCharacterId' => 13, 'text' => 'Ask about the bridge.']);
        self::assertTrue($sent['ok']);
        self::assertCount(1, $context->gameService->turns);
        self::assertSame(12, $context->gameService->turns[0]['speaker']);
        self::assertFalse($context->gameService->turns[0]['options']['rechat']);

        for ($hop = 1; $hop <= 4; ++$hop) {
            $last = $context->gameService->turns[$hop - 1];
            $manager->onReplyCompleted(new DialogueReplyCompletedEvent(
                'req-' . $hop,
                'pt-1',
                null,
                $last['speaker'],
                "Line {$hop}",
                [],
                100 + $hop,
                TurnKind::PLUGIN_TURN,
                $last['turnId'],
            ));
            $manager->onTurnCompleted(new TurnCompletedEvent(
                'pt-1', $last['turnId'], 'start_turn', 'full', (int) $last['speaker'], null,
                TurnCompletedEvent::SPOKEN, null, '2026-12-28T00:00:00Z'
            ));
        }

        self::assertCount(4, $context->gameService->turns);
        self::assertSame([12, 13, 12, 13], array_column($context->gameService->turns, 'speaker'));
        self::assertNull($manager->status()['activeTurn']);
        self::assertSame(4, $manager->status()['transcriptCount']);
        self::assertNotNull($hooks);
    }

    public function testStatusAt154SecondsKeepsPairTurnAndLateReplyStartsNextTurn(): void
    {
        $now = 1000;
        [$context, $manager] = $this->makeConversationRig(static function () use (&$now): int { return $now; });
        $manager->arm(['mode' => 'pair', 'actorIds' => [12, 13], 'maxTurns' => 2]);
        $manager->send(['speakerCharacterId' => 12, 'listenerCharacterId' => 13, 'text' => 'Ask about the bridge.']);
        $firstTurnId = $context->gameService->turns[0]['turnId'];

        $now += 154;
        self::assertSame($firstTurnId, $manager->status()['activeTurn']['turnId'] ?? null);
        $manager->onReplyCompleted(new DialogueReplyCompletedEvent(
            'r-late', 'pt-1', null, 12, 'The bridge is clear.', [], 1, TurnKind::PLUGIN_TURN, $firstTurnId
        ));

        self::assertCount(2, $context->gameService->turns);
        self::assertSame('turn-2', $manager->status()['activeTurn']['turnId']);
        self::assertSame(1, $manager->status()['transcriptCount']);
        self::assertSame([
            ['speaker' => 'Mira', 'listener' => 'Nils', 'text' => 'The bridge is clear.', 'turnId' => $firstTurnId],
        ], $context->store->get(SceneStore::KEY)['transcript']);
    }

    public function testLateTimedOutPairReplyAndSpokenCompletionSettleOnceInEitherOrder(): void
    {
        foreach (['reply_first', 'spoken_first', 'callback_first'] as $order) {
            $now = 1000;
            [$context, $manager] = $this->makeConversationRig(static function () use (&$now): int { return $now; });
            $manager->arm(['mode' => 'pair', 'actorIds' => [12, 13], 'includePlayer' => true, 'maxTurns' => 4]);
            $manager->send(['speakerCharacterId' => 12, 'listenerCharacterId' => 13, 'text' => 'Keep watch.']);
            $turnId = $context->gameService->turns[0]['turnId'];

            $now += 300;
            if ($order !== 'callback_first') {
                $timedOut = $manager->status();
                self::assertSame('expired', $timedOut['recentTurns'][0]['status']);
                self::assertSame('timeout', $timedOut['recentTurns'][0]['reason']);
                self::assertNull($timedOut['recentTurns'][0]['line']);
                self::assertStringNotContainsString('Keep watch.', json_encode($timedOut['recentTurns'], JSON_THROW_ON_ERROR));
                foreach ([
                    new DialogueReplyCompletedEvent('r-late', 'pt-foreign', null, 12, 'Wrong playthrough.', [], 1, TurnKind::PLUGIN_TURN, $turnId),
                    new DialogueReplyCompletedEvent('r-late', 'pt-1', null, 13, 'Wrong actor.', [], 1, TurnKind::PLUGIN_TURN, $turnId),
                    new DialogueReplyCompletedEvent('r-late', 'pt-1', null, 12, 'Wrong turn kind.', [], 1, TurnKind::PLAYER, $turnId),
                ] as $mismatchedReply) {
                    $manager->onReplyCompleted($mismatchedReply);
                }
                $afterMismatches = $manager->status();
                self::assertSame('expired', $afterMismatches['recentTurns'][0]['status']);
                self::assertSame('timeout', $afterMismatches['recentTurns'][0]['reason']);
                self::assertNull($afterMismatches['recentTurns'][0]['line']);
                self::assertSame(0, $afterMismatches['transcriptCount']);
            }

            $reply = new DialogueReplyCompletedEvent(
                'r-late', 'pt-1', null, 12, 'The bridge is clear.', [], 1, TurnKind::PLUGIN_TURN, $turnId
            );
            $spoken = new TurnCompletedEvent(
                'pt-1', $turnId, 'start_turn', 'full', 12, null, TurnCompletedEvent::SPOKEN, null, '2026-12-28T00:05:00Z'
            );
            if ($order === 'spoken_first') {
                $manager->onTurnCompleted($spoken);
                $manager->onReplyCompleted($reply);
            } else {
                $manager->onReplyCompleted($reply);
                $manager->onTurnCompleted($spoken);
            }
            $manager->onReplyCompleted(new DialogueReplyCompletedEvent(
                'r-late', 'pt-1', null, 12, 'A conflicting duplicate line.', [], 1, TurnKind::PLUGIN_TURN, $turnId
            ));

            $status = $manager->status();
            self::assertCount(1, $context->gameService->turns, $order);
            self::assertNull($status['activeTurn'], $order);
            self::assertSame('spoken', $status['recentTurns'][0]['status'], $order);
            self::assertNull($status['recentTurns'][0]['reason'], $order);
            self::assertSame('The bridge is clear.', $status['recentTurns'][0]['line'], $order);
            self::assertSame(2, $status['transcriptCount'], $order);
            self::assertSame([
                ['speaker' => 'Player', 'listener' => 'Mira', 'text' => 'Keep watch.', 'turnId' => $turnId],
                ['speaker' => 'Mira', 'listener' => 'Nils', 'text' => 'The bridge is clear.', 'turnId' => $turnId],
            ], $context->store->get(SceneStore::KEY)['transcript'], $order);
        }
    }

    public function testLateTimedOutNotPlayedReplyKeepsFailureAndNeverEntersTranscript(): void
    {
        foreach (['reply_first', 'failed_first'] as $order) {
            $now = 1000;
            [$context, $manager] = $this->makeConversationRig(static function () use (&$now): int { return $now; });
            $manager->arm(['mode' => 'pair', 'actorIds' => [12, 13], 'includePlayer' => true, 'maxTurns' => 4]);
            $manager->send(['speakerCharacterId' => 12, 'listenerCharacterId' => 13, 'text' => 'Keep watch.']);
            $turnId = $context->gameService->turns[0]['turnId'];
            $now += 300;
            $manager->status();

            $reply = new DialogueReplyCompletedEvent(
                'r-late', 'pt-1', null, 12, 'The line was generated but not played.', [], 1, TurnKind::PLUGIN_TURN, $turnId
            );
            $failed = new TurnCompletedEvent(
                'pt-1', $turnId, 'start_turn', 'full', 12, null, TurnCompletedEvent::FAILED, 'not_played', '2026-12-28T00:05:00Z'
            );
            if ($order === 'reply_first') {
                $manager->onReplyCompleted($reply);
                $manager->onTurnCompleted($failed);
            } else {
                $manager->onTurnCompleted($failed);
                $manager->onReplyCompleted($reply);
            }

            $status = $manager->status();
            self::assertCount(1, $context->gameService->turns, $order);
            self::assertNull($status['activeTurn'], $order);
            self::assertSame('failed', $status['recentTurns'][0]['status'], $order);
            self::assertSame('not_played', $status['recentTurns'][0]['reason'], $order);
            self::assertSame(0, $status['transcriptCount'], $order);
            self::assertSame([], $context->store->get(SceneStore::KEY)['transcript'], $order);
        }
    }

    public function testLateTimedOutPairEventsCannotCrossEndRearmOrReplaceNewerTurn(): void
    {
        $playerLine = 'PRIVATE PLAYER LINE CLEARED ON END';
        $now = 1000;
        [$context, $manager] = $this->makeConversationRig(static function () use (&$now): int { return $now; });
        $manager->arm(['mode' => 'pair', 'actorIds' => [12, 13], 'includePlayer' => true, 'maxTurns' => 4]);
        $manager->send(['speakerCharacterId' => 12, 'listenerCharacterId' => 13, 'text' => $playerLine]);
        $oldTurnId = $context->gameService->turns[0]['turnId'];
        $now += 300;
        $manager->status();

        $manager->end();
        $oldReply = new DialogueReplyCompletedEvent(
            'r-old', 'pt-1', null, 12, 'A late old reply.', [], 1, TurnKind::PLUGIN_TURN, $oldTurnId
        );
        $manager->onReplyCompleted($oldReply);
        $ended = $manager->status();
        self::assertSame('off', $ended['phase']);
        self::assertNull($ended['scene']);
        self::assertNull($ended['recentTurns'][0]['line']);
        self::assertSame(0, $ended['transcriptCount']);
        self::assertStringNotContainsString($playerLine, json_encode($context->store->get(SceneStore::KEY), JSON_THROW_ON_ERROR));

        $manager->arm(['mode' => 'pair', 'actorIds' => [12, 13], 'maxTurns' => 4]);
        $manager->send(['speakerCharacterId' => 12, 'listenerCharacterId' => 13, 'text' => 'New scene.']);
        $newTurnId = $context->gameService->turns[1]['turnId'];
        $manager->onReplyCompleted($oldReply);
        $manager->onTurnCompleted(new TurnCompletedEvent(
            'pt-1', $oldTurnId, 'start_turn', 'full', 12, null, TurnCompletedEvent::SPOKEN, null, '2026-12-28T00:05:00Z'
        ));

        $status = $manager->status();
        self::assertCount(2, $context->gameService->turns);
        self::assertSame($newTurnId, $status['activeTurn']['turnId']);
        self::assertSame(1, count($status['recentTurns']));
        self::assertSame('queued', $status['recentTurns'][0]['status']);
        self::assertNull($status['recentTurns'][0]['line']);
        self::assertSame(0, $status['transcriptCount']);
        self::assertSame([], $context->store->get(SceneStore::KEY)['transcript']);
    }

    public function testLateTimedOutPairReplyRestoresEarlierTranscriptWithoutRestarting(): void
    {
        $now = 1000;
        [$context, $manager] = $this->makeConversationRig(static function () use (&$now): int { return $now; });
        $manager->arm(['mode' => 'pair', 'actorIds' => [12, 13], 'maxTurns' => 1]);
        $manager->send(['speakerCharacterId' => 12, 'listenerCharacterId' => 13, 'text' => 'Old prompt.']);
        $oldTurnId = $context->gameService->turns[0]['turnId'];

        $now += 300;
        $manager->status();
        $manager->send(['speakerCharacterId' => 13, 'listenerCharacterId' => 12, 'text' => 'New prompt.']);
        $newTurnId = $context->gameService->turns[1]['turnId'];
        $manager->onReplyCompleted(new DialogueReplyCompletedEvent(
            'r-new', 'pt-1', null, 13, 'The new line.', [], 2, TurnKind::PLUGIN_TURN, $newTurnId
        ));
        $manager->onTurnCompleted(new TurnCompletedEvent(
            'pt-1', $newTurnId, 'start_turn', 'full', 13, null, TurnCompletedEvent::SPOKEN, null, '2026-12-28T00:05:00Z'
        ));

        $oldReply = new DialogueReplyCompletedEvent(
            'r-old-late', 'pt-1', null, 12, 'The old line.', [], 1, TurnKind::PLUGIN_TURN, $oldTurnId
        );
        $manager->onReplyCompleted($oldReply);
        $manager->onTurnCompleted(new TurnCompletedEvent(
            'pt-1', $oldTurnId, 'start_turn', 'full', 12, null, TurnCompletedEvent::SPOKEN, null, '2026-12-28T00:05:00Z'
        ));
        $manager->onReplyCompleted($oldReply);

        $status = $manager->status();
        self::assertCount(2, $context->gameService->turns);
        self::assertNull($status['activeTurn']);
        self::assertSame(['spoken', 'spoken'], array_column($status['recentTurns'], 'status'));
        self::assertSame(['The old line.', 'The new line.'], array_column($status['recentTurns'], 'line'));
        self::assertSame(2, $status['transcriptCount']);
        self::assertSame([
            ['speaker' => 'Mira', 'listener' => 'Nils', 'text' => 'The old line.', 'turnId' => $oldTurnId],
            ['speaker' => 'Nils', 'listener' => 'Mira', 'text' => 'The new line.', 'turnId' => $newTurnId],
        ], $context->store->get(SceneStore::KEY)['transcript']);
    }

    public function testPlayerListenerPauseEndAndPlayerInputStopContinuation(): void
    {
        // Player listener stops after 1 turn.
        [$context, $manager] = $this->makeConversationRig();
        $manager->arm(['mode' => 'pair', 'actorIds' => [12, 13], 'includePlayer' => true, 'maxTurns' => 4]);
        $manager->send(['speakerCharacterId' => 12, 'listenerCharacterId' => 0, 'text' => 'Good evening.']);
        self::assertSame('Good evening.', $context->gameService->turns[0]['options']['as_player']);
        $manager->onReplyCompleted(new DialogueReplyCompletedEvent('r1', 'pt-1', null, 12, 'Evening.', [], 1, TurnKind::PLUGIN_TURN, $context->gameService->turns[0]['turnId']));
        self::assertCount(1, $context->gameService->turns);

        // Pause stops future auto-turns.
        [$context, $manager] = $this->makeConversationRig();
        $manager->arm(['mode' => 'pair', 'actorIds' => [12, 13], 'maxTurns' => 4]);
        $manager->send(['speakerCharacterId' => 12, 'listenerCharacterId' => 13, 'text' => 'Start.']);
        $manager->pause();
        $manager->onReplyCompleted(new DialogueReplyCompletedEvent('r1', 'pt-1', null, 12, 'First.', [], 1, TurnKind::PLUGIN_TURN, $context->gameService->turns[0]['turnId']));
        self::assertCount(1, $context->gameService->turns);

        // Ordinary player input stops future auto-turns.
        [$context, $manager] = $this->makeConversationRig();
        $manager->arm(['mode' => 'pair', 'actorIds' => [12, 13], 'maxTurns' => 4]);
        $manager->send(['speakerCharacterId' => 12, 'listenerCharacterId' => 13, 'text' => 'Start.']);
        $manager->onPlayerInput();
        $manager->onReplyCompleted(new DialogueReplyCompletedEvent('r1', 'pt-1', null, 12, 'First.', [], 1, TurnKind::PLUGIN_TURN, $context->gameService->turns[0]['turnId']));
        self::assertCount(1, $context->gameService->turns);

        // Failed turn clears activeTurn and stops auto-turns.
        [$context, $manager] = $this->makeConversationRig();
        $manager->arm(['mode' => 'pair', 'actorIds' => [12, 13], 'maxTurns' => 4]);
        $manager->send(['speakerCharacterId' => 12, 'listenerCharacterId' => 13, 'text' => 'Start.']);
        $manager->onTurnCompleted(new TurnCompletedEvent('pt-1', $context->gameService->turns[0]['turnId'], 'start_turn', 'full', 12, null, TurnCompletedEvent::FAILED, 'cancelled', '2026-12-28T00:00:00Z'));
        self::assertNull($manager->status()['activeTurn']);
        self::assertCount(1, $context->gameService->turns);
    }

    public function testGroupRoundRobinCyclesThroughCast(): void
    {
        [$context, $manager] = $this->makeConversationRig();
        $manager->arm(['mode' => 'group', 'actorIds' => [12, 13, 14], 'maxTurns' => 3]);
        $manager->send(['speakerCharacterId' => 12, 'listenerCharacterId' => 13, 'text' => 'Open discussion.']);
        for ($hop = 1; $hop <= 3; ++$hop) {
            $last = $context->gameService->turns[$hop - 1];
            $manager->onReplyCompleted(new DialogueReplyCompletedEvent(
                'g-' . $hop,
                'pt-1',
                null,
                $last['speaker'],
                "Group line {$hop}",
                [],
                200 + $hop,
                TurnKind::PLUGIN_TURN,
                $last['turnId'],
            ));
            $manager->onTurnCompleted(new TurnCompletedEvent(
                'pt-1', $last['turnId'], 'start_turn', 'full', (int) $last['speaker'], null,
                TurnCompletedEvent::SPOKEN, null, '2026-12-28T00:00:00Z'
            ));
        }
        self::assertSame([12, 13, 14], array_column($context->gameService->turns, 'speaker'));
    }

    public function testCastRecoversNearestSameLocationSightingsAndArmUsesThatCast(): void
    {
        $events = [
            ['eventId' => 50, 'playthroughId' => 'pt-1', 'eventType' => 'location', 'gamets' => 100000, 'locationId' => 7, 'charactersPresent' => []],
            ['eventId' => 49, 'playthroughId' => 'pt-1', 'eventType' => 'player.action', 'gamets' => 99950, 'locationId' => 7, 'charactersPresent' => [
                ['player' => true], ['character_id' => 12, 'role' => 'actor'], ['character_id' => 13, 'role' => 'target'],
            ]],
            ['eventId' => 48, 'playthroughId' => 'pt-1', 'eventType' => 'dialogue', 'gamets' => 99940, 'locationId' => 7, 'charactersPresent' => [
                ['character_id' => 14, 'role' => 'listener'],
            ]],
            ['eventId' => 47, 'playthroughId' => 'pt-1', 'eventType' => 'location', 'gamets' => 99900, 'locationId' => 6, 'charactersPresent' => [
                ['character_id' => 14, 'role' => 'present'],
            ]],
        ];
        $context = new TestPluginContext();
        $store = new SceneStore($context->saveStore());
        $manager = new SceneManager($context, $store, new SoloReflector($context), null, [
            'playthroughActive' => static fn (): bool => true,
            'playthrough' => static fn (): array => ['id' => 'pt-1', 'gamets' => 100000, 'gametm' => 0],
            'nearbyActors' => static fn (): array => ['eventId' => 50, 'gamets' => 100000, 'actors' => []],
            'recentEvents' => static fn (): array => $events,
            'getNpc' => static fn (int $id): ?array => isset([12 => 'Mira', 13 => 'Nils', 14 => 'Talia'][$id])
                ? ['characterId' => $id, 'name' => [12 => 'Mira', 13 => 'Nils', 14 => 'Talia'][$id], 'isDead' => false]
                : null,
        ]);

        $cast = $manager->cast();
        self::assertSame(50, $cast['eventId']);
        self::assertSame(100000, $cast['gamets']);
        self::assertSame([
            ['characterId' => 12, 'name' => 'Mira', 'role' => 'actor'],
            ['characterId' => 13, 'name' => 'Nils', 'role' => 'target'],
        ], $cast['actors']);

        $armed = $manager->arm(['mode' => 'pair', 'actorIds' => [13, 12]]);
        self::assertTrue($armed['ok']);
        self::assertSame([13, 12], array_column($armed['scene']['actors'], 'characterId'));
        $refused = $manager->arm(['mode' => 'pair', 'actorIds' => [12, 14]]);
        self::assertFalse($refused['ok']);
        self::assertSame('bad_request', $refused['error']);
    }

    public function testCastRejectsDeadUnknownAndStaleActorsWithoutNameFallback(): void
    {
        $historyReads = 0;
        $context = new TestPluginContext();
        $manager = new SceneManager($context, new SceneStore($context->saveStore()), new SoloReflector($context), null, [
            'playthrough' => static fn (): array => ['id' => 'pt-1', 'gamets' => 200000, 'gametm' => 0],
            'nearbyActors' => static fn (): array => ['eventId' => 60, 'gamets' => 200000, 'actors' => [
                ['characterId' => 12, 'name' => 'Guessed Dead'], ['characterId' => 13, 'name' => 'Guessed Unknown'],
                ['characterId' => 14, 'name' => 'Unlinked'], ['characterId' => 15, 'name' => 'Dynamic NPC'],
            ]],
            'recentEvents' => static function () use (&$historyReads): array {
                ++$historyReads;
                return [];
            },
            'getNpc' => static fn (int $id): ?array => match ($id) {
                12 => ['characterId' => 12, 'name' => 'Mira', 'isDead' => true],
                14 => ['characterId' => 14, 'name' => 'Unlinked', 'isDead' => false, 'plugin' => null],
                15 => ['characterId' => 15, 'name' => 'Dynamic NPC', 'isDead' => false, 'plugin' => ''],
                default => null,
            },
        ]);
        self::assertSame([15], array_column($manager->cast()['actors'], 'characterId'));
        self::assertSame(0, $historyReads, 'Raw nearby rows with dead or unavailable profiles must not be replaced by older sightings.');

        $stale = new SceneManager($context, new SceneStore(new InMemoryPluginStore()), new SoloReflector($context), null, [
            'playthrough' => static fn (): array => ['id' => 'pt-1', 'gamets' => 200000, 'gametm' => 0],
            'nearbyActors' => static fn (): array => ['eventId' => 61, 'gamets' => 150000, 'actors' => [
                ['characterId' => 14, 'name' => 'Talia'],
            ]],
            'getNpc' => static fn (int $id): array => ['characterId' => $id, 'name' => 'Talia', 'isDead' => false],
        ]);
        self::assertSame([], $stale->cast()['actors']);
    }

    public function testNewerEmptyDialogueStopsCastRecoveryAndOldPlaythroughEventsAreIgnored(): void
    {
        $events = [
            ['eventId' => 70, 'playthroughId' => 'pt-1', 'eventType' => 'location', 'gamets' => 300000, 'locationId' => 7, 'charactersPresent' => []],
            ['eventId' => 69, 'playthroughId' => 'pt-1', 'eventType' => 'dialogue', 'gamets' => 299990, 'locationId' => 7, 'charactersPresent' => []],
            ['eventId' => 68, 'playthroughId' => 'pt-1', 'eventType' => 'player.action', 'gamets' => 299980, 'locationId' => 7, 'charactersPresent' => [
                ['character_id' => 12, 'role' => 'actor'],
            ]],
        ];
        $context = new TestPluginContext();
        $manager = new SceneManager($context, new SceneStore($context->saveStore()), new SoloReflector($context), null, [
            'playthrough' => static fn (): array => ['id' => 'pt-1', 'gamets' => 300000, 'gametm' => 0],
            'nearbyActors' => static fn (): array => ['eventId' => 70, 'gamets' => 300000, 'actors' => []],
            'recentEvents' => static fn (): array => $events,
            'getNpc' => static fn (int $id): array => ['characterId' => $id, 'name' => 'Mira', 'isDead' => false],
        ]);
        self::assertSame([], $manager->cast()['actors']);

        $events[1]['eventType'] = 'player.action';
        $events[1]['charactersPresent'] = [['player' => true]];
        foreach ([
            ['playthroughId' => 'pt-old', 'locationId' => 7],
            ['playthroughId' => 'pt-1', 'locationId' => 6],
        ] as $boundary) {
            $events[2]['playthroughId'] = $boundary['playthroughId'];
            $events[2]['locationId'] = $boundary['locationId'];
            $manager = new SceneManager($context, new SceneStore(new InMemoryPluginStore()), new SoloReflector($context), null, [
                'playthrough' => static fn (): array => ['id' => 'pt-1', 'gamets' => 300000, 'gametm' => 0],
                'nearbyActors' => static fn (): array => ['eventId' => 70, 'gamets' => 300000, 'actors' => []],
                'recentEvents' => static fn (): array => $events,
                'getNpc' => static fn (int $id): array => ['characterId' => $id, 'name' => 'Mira', 'isDead' => false],
            ]);
            self::assertSame([], $manager->cast()['actors']);
        }
    }

    public function testLiveCastWinsAndArmRechecksItWithoutReadingFallback(): void
    {
        $liveReads = 0;
        $snapshotReads = 0;
        $profileReads = [];
        $context = new TestPluginContext();
        $manager = new SceneManager($context, new SceneStore($context->saveStore()), new SoloReflector($context), null, [
            'playthroughActive' => static fn (): bool => true,
            'playthrough' => static fn (): array => ['id' => 'pt-1', 'gamets' => 100000, 'gametm' => 0],
            'liveNearby' => static function () use (&$liveReads): array {
                ++$liveReads;
                return [
                    ['characterId' => 12, 'role' => 'present', 'profile' => [
                        'characterId' => 12, 'name' => 'Mira', 'isDead' => false, 'plugin' => '',
                    ]],
                    ['characterId' => 13, 'role' => 'present', 'profile' => [
                        'characterId' => 12, 'name' => 'Wrong identity', 'isDead' => false,
                    ]],
                ];
            },
            'nearbyActors' => static function () use (&$snapshotReads): array {
                ++$snapshotReads;
                return ['eventId' => 1, 'gamets' => 1, 'actors' => []];
            },
            'getNpc' => static function (int $id) use (&$profileReads): ?array {
                $profileReads[] = $id;
                return $id === 13 ? ['characterId' => 13, 'name' => 'Nils', 'isDead' => false] : null;
            },
        ]);

        $cast = $manager->cast();
        self::assertTrue($cast['ok']);
        self::assertNull($cast['eventId']);
        self::assertNull($cast['gamets']);
        self::assertSame([12, 13], array_column($cast['actors'], 'characterId'));
        self::assertSame([13], $profileReads, 'Only the mismatched live profile should be reloaded.');

        $armed = $manager->arm(['mode' => 'pair', 'actorIds' => [12, 13]]);
        self::assertTrue($armed['ok']);
        self::assertSame(2, $liveReads, 'Arm must recheck the current live cast.');
        self::assertSame(0, $snapshotReads, 'Authoritative live rows must bypass old snapshots and history.');
    }

    public function testAuthoritativeEmptyLiveCastDoesNotReuseFreshHistory(): void
    {
        $snapshotReads = 0;
        $manager = new SceneManager(new TestPluginContext(), new SceneStore(new InMemoryPluginStore()), new SoloReflector(new TestPluginContext()), null, [
            'playthrough' => static fn (): array => ['id' => 'pt-1', 'gamets' => 200000, 'gametm' => 0],
            'liveNearby' => static fn (): array => [],
            'nearbyActors' => static function () use (&$snapshotReads): array {
                ++$snapshotReads;
                return ['eventId' => 1, 'gamets' => 200000, 'actors' => [['characterId' => 12, 'role' => 'present']]];
            },
            'getNpc' => static fn (int $id): array => ['characterId' => $id, 'name' => 'Mira', 'isDead' => false],
        ]);

        self::assertSame([], $manager->cast()['actors']);
        self::assertSame(0, $snapshotReads);
    }

    public function testLiveScannerFailureFallsBackThroughFreshMenuDialogueAnchor(): void
    {
        $context = new TestPluginContext();
        $manager = new SceneManager($context, new SceneStore($context->saveStore()), new SoloReflector($context), null, [
            'playthrough' => static fn (): array => ['id' => 'pt-1', 'gamets' => 300000, 'gametm' => 0],
            'liveNearby' => static function (): never { throw new RuntimeException('synthetic timeout'); },
            'nearbyActors' => static fn (): array => ['eventId' => 50, 'gamets' => 300000, 'actors' => []],
            'recentEvents' => static fn (): array => [
                ['eventId' => 50, 'playthroughId' => 'pt-1', 'eventType' => 'menu_dialogue', 'gamets' => 300000, 'locationId' => 7, 'charactersPresent' => []],
                ['eventId' => 49, 'playthroughId' => 'pt-1', 'eventType' => 'player.action', 'gamets' => 299990, 'locationId' => 7, 'charactersPresent' => [
                    ['character_id' => 12, 'role' => 'actor'],
                ]],
            ],
            'getNpc' => static fn (int $id): array => ['characterId' => $id, 'name' => 'Mira', 'isDead' => false],
        ]);

        $cast = $manager->cast();
        self::assertSame(50, $cast['eventId']);
        self::assertSame(300000, $cast['gamets']);
        self::assertSame([12], array_column($cast['actors'], 'characterId'));
    }

    public function testOutdoorHistoryFallbackRequiresSameNullLocationAndRejectsTravelBoundary(): void
    {
        $baseEvents = [
            ['eventId' => 80, 'playthroughId' => 'pt-1', 'eventType' => 'npc.action', 'gamets' => 400000, 'locationId' => null, 'charactersPresent' => []],
            ['eventId' => 79, 'playthroughId' => 'pt-1', 'eventType' => 'player.action', 'gamets' => 399990, 'locationId' => null, 'charactersPresent' => [
                ['character_id' => 12, 'role' => 'present'],
            ]],
        ];
        $context = new TestPluginContext();
        $makeManager = static function (array $events) use ($context): SceneManager {
            return new SceneManager($context, new SceneStore(new InMemoryPluginStore()), new SoloReflector($context), null, [
                'playthrough' => static fn (): array => ['id' => 'pt-1', 'gamets' => 400000, 'gametm' => 0],
                'liveNearby' => static fn (): ?array => null,
                'nearbyActors' => static fn (): array => ['eventId' => $events[0]['eventId'], 'gamets' => $events[0]['gamets'], 'actors' => []],
                'recentEvents' => static fn (): array => $events,
                'getNpc' => static fn (int $id): array => ['characterId' => $id, 'name' => 'Mira', 'isDead' => false],
            ]);
        };

        self::assertSame([12], array_column($makeManager($baseEvents)->cast()['actors'], 'characterId'));
        $baseEvents[1]['locationId'] = 7;
        self::assertSame([], array_column($makeManager($baseEvents)->cast()['actors'], 'characterId'), 'A non-null location after an outdoor anchor is a travel boundary.');

        $arrivalEvents = [
            ['eventId' => 82, 'playthroughId' => 'pt-1', 'eventType' => 'location', 'gamets' => 400000, 'locationId' => null, 'charactersPresent' => []],
            ['eventId' => 81, 'playthroughId' => 'pt-1', 'eventType' => 'player.action', 'gamets' => 399990, 'locationId' => null, 'charactersPresent' => [
                ['character_id' => 12, 'role' => 'present'],
            ]],
        ];
        self::assertSame([], array_column($makeManager($arrivalEvents)->cast()['actors'], 'characterId'), 'A fresh outdoor arrival must not recover actors from before travel.');
    }

    public function testCastRejectsSaveSwitchDuringLiveAndFallbackReads(): void
    {
        foreach (['live', 'snapshot', 'profile'] as $switchAt) {
            $activePlaythroughId = 'pt-1';
            $snapshotReads = 0;
            $profileReads = 0;
            $context = new TestPluginContext();
            $manager = new SceneManager($context, new SceneStore($context->saveStore()), new SoloReflector($context), null, [
                'playthrough' => static function () use (&$activePlaythroughId): array { return ['id' => $activePlaythroughId, 'gamets' => 600000, 'gametm' => 0]; },
                'liveNearby' => static function () use (&$activePlaythroughId, $switchAt): array {
                    if ($switchAt === 'live') {
                        $activePlaythroughId = 'pt-2';
                        return [['characterId' => 12, 'role' => 'present']];
                    }
                    throw new RuntimeException('synthetic timeout');
                },
                'nearbyActors' => static function () use (&$activePlaythroughId, &$snapshotReads, $switchAt): array {
                    ++$snapshotReads;
                    if ($switchAt === 'snapshot') {
                        $activePlaythroughId = 'pt-2';
                    }
                    return ['eventId' => 60, 'gamets' => 600000, 'actors' => [['characterId' => 12, 'role' => 'present']]];
                },
                'getNpc' => static function (int $id) use (&$activePlaythroughId, &$profileReads, $switchAt): array {
                    ++$profileReads;
                    if ($switchAt === 'profile') {
                        $activePlaythroughId = 'pt-2';
                    }
                    return ['characterId' => $id, 'name' => 'Mira', 'isDead' => false];
                },
            ]);

            self::assertSame('cast_unavailable', $manager->cast()['error'], "A save switch during {$switchAt} must reject this cast.");
            self::assertSame($switchAt === 'live' ? 0 : 1, $snapshotReads);
            self::assertSame($switchAt === 'snapshot' ? 0 : 1, $profileReads);
        }
    }

    public function testPlayerAndDirectionTextUseTheirCHIMLimitsAndConnectionErrorStaysAmbiguous(): void
    {
        [$context, $manager] = $this->makeConversationRig();
        $manager->arm(['mode' => 'pair', 'actorIds' => [12, 13], 'includePlayer' => true, 'maxTurns' => 1]);
        $tooLongPlayer = $manager->send([
            'speakerCharacterId' => 12,
            'listenerCharacterId' => 0,
            'text' => str_repeat('p', 1001),
        ]);
        self::assertSame('bad_request', $tooLongPlayer['error']);
        $playerLine = $manager->send([
            'speakerCharacterId' => 12,
            'listenerCharacterId' => 0,
            'text' => str_repeat('p', 1000),
        ]);
        self::assertTrue($playerLine['ok']);

        [$context, $manager] = $this->makeConversationRig();
        $manager->arm(['mode' => 'pair', 'actorIds' => [12, 13], 'maxTurns' => 1]);
        $tooLongDirection = $manager->send([
            'speakerCharacterId' => 12,
            'listenerCharacterId' => 13,
            'text' => str_repeat('d', 2001),
        ]);
        self::assertSame('bad_request', $tooLongDirection['error']);
        $direction = $manager->send([
            'speakerCharacterId' => 12,
            'listenerCharacterId' => 13,
            'text' => str_repeat('d', 2000),
        ]);
        self::assertTrue($direction['ok']);

        [$context, $manager] = $this->makeConversationRig();
        $manager->arm(['mode' => 'pair', 'actorIds' => [12, 13], 'maxTurns' => 1]);
        $context->gameService->failNext = true;
        $failure = $manager->send(['speakerCharacterId' => 12, 'listenerCharacterId' => 13, 'text' => 'Check the gate.']);
        self::assertSame('turn_start_failed', $failure['error']);
        self::assertStringContainsString('paused or unfocused', $failure['message']);
        self::assertStringContainsString('connection may be unavailable', $failure['message']);
    }

    public function testNotPlayedKeepsRecentTextButRemovesOnlyThatTurnFromTranscript(): void
    {
        [$context, $manager] = $this->makeConversationRig();
        $manager->arm(['mode' => 'pair', 'actorIds' => [12, 13], 'includePlayer' => true, 'maxTurns' => 1]);
        $manager->send(['speakerCharacterId' => 12, 'listenerCharacterId' => 13, 'text' => 'Wait here.']);
        $turnId = $context->gameService->turns[0]['turnId'];
        $manager->onReplyCompleted(new DialogueReplyCompletedEvent(
            'r-not-played', 'pt-1', null, 12, 'The line was generated but not played.', [], 1, TurnKind::PLUGIN_TURN, $turnId
        ));
        $beforeFailure = $manager->status();
        self::assertSame('The line was generated but not played.', $beforeFailure['recentTurns'][0]['line']);
        self::assertSame(2, $beforeFailure['transcriptCount']);
        self::assertSame([$turnId, $turnId], array_column($context->store->get(SceneStore::KEY)['transcript'], 'turnId'));

        $manager->onTurnCompleted(new TurnCompletedEvent(
            'pt-1', $turnId, 'start_turn', 'full', 12, null, TurnCompletedEvent::FAILED, 'not_played', '2026-12-28T00:00:00Z'
        ));
        $afterFailure = $manager->status();
        self::assertSame(0, $afterFailure['transcriptCount']);
        self::assertSame('failed', $afterFailure['recentTurns'][0]['status']);
        self::assertSame('not_played', $afterFailure['recentTurns'][0]['reason']);
        self::assertSame('The line was generated but not played.', $afterFailure['recentTurns'][0]['line']);

        [$context, $manager] = $this->makeConversationRig();
        $manager->arm(['mode' => 'pair', 'actorIds' => [12, 13], 'maxTurns' => 4]);
        $manager->send(['speakerCharacterId' => 12, 'listenerCharacterId' => 13, 'text' => 'Wait here.']);
        $turnId = $context->gameService->turns[0]['turnId'];
        $manager->onTurnCompleted(new TurnCompletedEvent(
            'pt-1', $turnId, 'start_turn', 'full', 12, null, TurnCompletedEvent::FAILED, 'not_played', '2026-12-28T00:00:00Z'
        ));
        $manager->onReplyCompleted(new DialogueReplyCompletedEvent(
            'r-late', 'pt-1', null, 12, 'Late reply.', [], 2, TurnKind::PLUGIN_TURN, $turnId
        ));
        self::assertCount(1, $context->gameService->turns);
        self::assertSame(0, $manager->status()['transcriptCount']);
        self::assertNull($manager->status()['recentTurns'][0]['line'] ?? null);
    }

    public function testSceneHooksFilterContextStripMarkerAndIgnoreForeignTurns(): void
    {
        [$context, $manager, $hooks] = $this->makeConversationRig();
        $manager->arm(['mode' => 'pair', 'actorIds' => [12, 13], 'bystanders' => 'exclude', 'turnLength' => 'short', 'allowActions' => false, 'sceneCard' => 'Secret talk.']);
        $manager->send(['speakerCharacterId' => 12, 'listenerCharacterId' => 13, 'text' => 'Whisper about the vault.']);
        $turn = $context->gameService->turns[0];

        $payload = new ContextSectionsPayload('pt-1', 12, 100, 'chain-owned', [
            'history' => [['speaker' => 'Player', 'text' => 'UNRELATED_HISTORY']],
            'playerLook' => 'Tall Nord',
            'nearbyActors' => [['name' => 'Bystander']],
            'actions' => [['name' => 'GiveItem', 'description' => 'give']],
        ], npcName: 'Mira', turnKind: TurnKind::PLUGIN_TURN);

        $filtered = $hooks->onContextSections($payload);
        self::assertArrayNotHasKey('history', $filtered->sections);
        self::assertArrayNotHasKey('playerLook', $filtered->sections);
        self::assertArrayNotHasKey('nearbyActors', $filtered->sections);
        self::assertContains('GiveItem', $filtered->hiddenActions());
        self::assertContains('attack', $filtered->hiddenActions());
        self::assertSame(['listener_character_id' => 13], $filtered->forcedReplyFields());
        $sectionText = json_encode($filtered->pluginSections(), JSON_THROW_ON_ERROR);
        self::assertStringContainsString('Secret talk.', $sectionText);
        self::assertStringContainsString('one or two sentences', $sectionText);

        // Foreign plugin turn is untouched.
        $foreign = new ContextSectionsPayload('pt-1', 12, 100, 'chain-foreign', [
            'history' => [['speaker' => 'Player', 'text' => 'KEEP_ME']],
        ], npcName: 'Mira', turnKind: TurnKind::PLUGIN_TURN);
        self::assertSame($foreign, $hooks->onContextSections($foreign));

        // Non-PLUGIN_TURN is untouched.
        $ordinary = new ContextSectionsPayload('pt-1', 12, 100, 'chain-owned', [
            'history' => [['speaker' => 'Player', 'text' => 'KEEP_ME']],
        ], npcName: 'Mira', turnKind: TurnKind::PLAYER);
        self::assertSame($ordinary, $hooks->onContextSections($ordinary));

        // Prompt messages hook strips [PCV:marker] and <speech_to_answer>.
        $prompt = new PromptMessagesPayload('req-1', [
            ['role' => 'system', 'content' => "<player_identity>Secret Hero</player_identity>\n<pcv_scene>Keep scene</pcv_scene>"],
            ['role' => 'user', 'content' => "<speech_to_answer>...</speech_to_answer>\nDirection: " . $turn['instruction']],
        ], TurnKind::PLUGIN_TURN);
        $rewritten = $hooks->onPromptMessages($prompt);
        $joined = json_encode($rewritten->messages, JSON_THROW_ON_ERROR);
        self::assertStringNotContainsString('[PCV:', $joined);
        self::assertStringNotContainsString('Secret Hero', $joined);
        self::assertStringNotContainsString('<speech_to_answer>', $joined);
        self::assertStringContainsString('Keep scene', $joined);
        self::assertStringContainsString('Whisper about the vault.', $joined);

        // Unmarked prompt is untouched.
        $unmarked = new PromptMessagesPayload('req-2', [['role' => 'user', 'content' => 'Ordinary prompt']], TurnKind::PLUGIN_TURN);
        self::assertSame($unmarked, $hooks->onPromptMessages($unmarked));
    }

    public function testSoloPausedBeforeWorkerRunsDoesNotCallLlmOrSay(): void
    {
        $chatCalls = 0;
        $sayCalls = 0;
        $context = new TestPluginContext();
        $store = new SceneStore($context->saveStore());
        $reflector = new SoloReflector($context, [
            'getNpc' => static fn (int $id): array => ['characterId' => $id, 'name' => 'Lydia', 'isDead' => false],
            'listMemories' => static fn (): array => [],
            'recentSpeech' => static fn (): array => [],
            'replyLanguage' => static fn (): string => 'auto',
            'chat' => static function () use (&$chatCalls): string {
                ++$chatCalls;
                return 'Should not generate.';
            },
            'say' => static function () use (&$sayCalls): bool {
                ++$sayCalls;
                return true;
            },
        ]);
        $manager = new SceneManager($context, $store, $reflector, null, [
            'playthroughActive' => static fn (): bool => true,
            'playthrough' => static fn (): array => ['id' => 'pt-1', 'gamets' => 1000, 'gametm' => 0],
            'nearbyActors' => self::nearbyRows([10 => 'Lydia']),
            'getNpc' => static fn (int $id): array => ['characterId' => $id, 'name' => 'Lydia', 'isDead' => false],
        ]);
        $worker = new SoloWorker($manager);

        $manager->arm(['mode' => 'solo', 'actorIds' => [10]]);
        $manager->send(['text' => 'Reflect quietly.']);
        $manager->pause();

        self::assertSame(0, $worker->pendingUnits());
        $report = $worker->run(new WorkerLimits(1, 30000));
        self::assertSame(WorkerReport::IDLE, $report->status());
        self::assertSame(0, $chatCalls);
        self::assertSame(0, $sayCalls);
        self::assertSame('cancelled', $manager->status()['pendingSolo']['status']);
    }

    public function testSoloEndedOrPausedDuringLlmGenerationCancelsBeforeSay(): void
    {
        foreach (['end', 'pause'] as $action) {
            $chatCalls = 0;
            $sayCalls = 0;
            $context = new TestPluginContext();
            $store = new SceneStore($context->saveStore());
            $manager = null;
            $reflector = new SoloReflector($context, [
                'getNpc' => static fn (int $id): array => ['characterId' => $id, 'name' => 'Lydia', 'isDead' => false],
                'listMemories' => static fn (): array => [],
                'recentSpeech' => static fn (): array => [],
                'replyLanguage' => static fn (): string => 'auto',
                'chat' => static function () use (&$chatCalls, &$manager, $action): string {
                    ++$chatCalls;
                    $manager->{$action}();
                    return 'Too late to speak.';
                },
                'say' => static function () use (&$sayCalls): bool {
                    ++$sayCalls;
                    return true;
                },
            ]);
            $manager = new SceneManager($context, $store, $reflector, null, [
                'playthroughActive' => static fn (): bool => true,
                'playthrough' => static fn (): array => ['id' => 'pt-1', 'gamets' => 1000, 'gametm' => 0],
                'nearbyActors' => self::nearbyRows([10 => 'Lydia']),
                'getNpc' => static fn (int $id): array => ['characterId' => $id, 'name' => 'Lydia', 'isDead' => false],
            ]);
            $worker = new SoloWorker($manager);

            $manager->arm(['mode' => 'solo', 'actorIds' => [10]]);
            $manager->send(['text' => 'Reflect quietly.']);
            $worker->run(new WorkerLimits(1, 30000));

            self::assertSame(1, $chatCalls, "Expected 1 LLM call for {$action}");
            self::assertSame(0, $sayCalls, "Expected 0 say() calls for {$action}");
            $status = $manager->status();
            self::assertSame('cancelled', $status['pendingSolo']['status']);
            self::assertSame('cancelled', $status['recentTurns'][0]['status']);
        }
    }

    public function testDuplicateRequestIdPreventsDoubleSendInSoloAndPair(): void
    {
        // Solo dedup even after first reflection completed.
        $sayCalls = 0;
        $context = new TestPluginContext();
        $store = new SceneStore($context->saveStore());
        $reflector = new SoloReflector($context, [
            'getNpc' => static fn (int $id): array => ['characterId' => $id, 'name' => 'Lydia', 'isDead' => false],
            'listMemories' => static fn (): array => [],
            'recentSpeech' => static fn (): array => [],
            'replyLanguage' => static fn (): string => 'auto',
            'chat' => static fn (): string => 'Quiet morning.',
            'say' => static function () use (&$sayCalls): bool {
                ++$sayCalls;
                return true;
            },
        ]);
        $manager = new SceneManager($context, $store, $reflector, null, [
            'playthroughActive' => static fn (): bool => true,
            'playthrough' => static fn (): array => ['id' => 'pt-1', 'gamets' => 1000, 'gametm' => 0],
            'nearbyActors' => self::nearbyRows([10 => 'Lydia']),
            'getNpc' => static fn (int $id): array => ['characterId' => $id, 'name' => 'Lydia', 'isDead' => false],
        ]);
        $worker = new SoloWorker($manager);

        $manager->arm(['mode' => 'solo', 'actorIds' => [10]]);
        $first = $manager->send(['text' => 'Reflect.', 'requestId' => 'req-solo-1']);
        self::assertTrue($first['ok']);
        self::assertTrue($first['queued']);
        $worker->run(new WorkerLimits(1, 30000));
        self::assertSame(1, $sayCalls);

        $dup = $manager->send(['text' => 'Reflect.', 'requestId' => 'req-solo-1']);
        self::assertTrue($dup['ok']);
        self::assertTrue($dup['duplicate']);
        self::assertSame(0, $worker->pendingUnits());
        self::assertSame(1, $sayCalls);

        // Pair dedup even after turn completed and cleared activeTurn.
        [$pairCtx, $pairManager] = $this->makeConversationRig();
        $pairManager->arm(['mode' => 'pair', 'actorIds' => [12, 13], 'maxTurns' => 1]);
        $pairFirst = $pairManager->send([
            'speakerCharacterId' => 12,
            'listenerCharacterId' => 13,
            'text' => 'Ask about the road.',
            'requestId' => 'req-pair-1',
        ]);
        self::assertTrue($pairFirst['ok']);
        $turnId = $pairCtx->gameService->turns[0]['turnId'];
        $pairManager->onReplyCompleted(new DialogueReplyCompletedEvent('r-1', 'pt-1', null, 12, 'All clear.', [], 1, TurnKind::PLUGIN_TURN, $turnId));

        $pairDup = $pairManager->send([
            'speakerCharacterId' => 12,
            'listenerCharacterId' => 13,
            'text' => 'Ask about the road.',
            'requestId' => 'req-pair-1',
        ]);
        self::assertTrue($pairDup['ok']);
        self::assertTrue($pairDup['duplicate']);
        self::assertCount(1, $pairCtx->gameService->turns);
    }

    public function testSoloReflectorCallsMindPoisoningEvaluateReflectionAndHandlesAbsence(): void
    {
        $captured = null;
        $mpService = new class ($captured) {
            public function __construct(public mixed &$captured) {}
            /** @param array<string, mixed> $request @return array{status: string, sourceEventId: int} */
            public function evaluateReflection(array $request): array
            {
                $this->captured = $request;
                return ['status' => 'accepted', 'sourceEventId' => 42];
            }
        };

        $context = new TestPluginContext();
        $store = new SceneStore($context->saveStore());
        $reflector = new SoloReflector($context, [
            'getNpc' => static fn (int $id): array => ['characterId' => $id, 'name' => 'Lydia', 'isDead' => false],
            'listMemories' => static fn (): array => [],
            'recentSpeech' => static fn (): array => [],
            'replyLanguage' => static fn (): string => 'auto',
            'chat' => static fn (): string => 'Aela has always stood by the Companions.',
            'say' => static fn (): bool => true,
            'mindPoisoning' => static fn (): object => $mpService,
        ]);
        $manager = new SceneManager($context, $store, $reflector, null, [
            'playthroughActive' => static fn (): bool => true,
            'playthrough' => static fn (): array => ['id' => 'pt-1', 'gamets' => 1000, 'gametm' => 0],
            'nearbyActors' => self::nearbyRows([10 => 'Lydia']),
            'getNpc' => static fn (int $id): array => ['characterId' => $id, 'name' => 'Lydia', 'isDead' => false],
        ]);
        $worker = new SoloWorker($manager);

        $manager->arm(['mode' => 'solo', 'actorIds' => [10]]);
        $manager->send(['text' => 'Think about Aela.']);
        $worker->run(new WorkerLimits(1, 30000));

        self::assertSame([
            'version' => 1,
            'ownerId' => 10,
            'text' => 'Aela has always stood by the Companions.',
            'direction' => 'Think about Aela.',
        ], $captured);
        self::assertSame('done', $manager->status()['pendingSolo']['status']);
        self::assertSame('accepted', $manager->status()['pendingSolo']['mindPoisoning']);

        // Throwing MP service never breaks Solo speech delivery.
        $failingMp = new class {
            /** @param array<string, mixed> $request @return array<string, mixed> */
            public function evaluateReflection(array $request): array
            {
                throw new RuntimeException('mp_boom');
            }
        };
        $store2 = new SceneStore(new InMemoryPluginStore());
        $reflector2 = new SoloReflector($context, [
            'getNpc' => static fn (int $id): array => ['characterId' => $id, 'name' => 'Lydia', 'isDead' => false],
            'listMemories' => static fn (): array => [],
            'recentSpeech' => static fn (): array => [],
            'replyLanguage' => static fn (): string => 'auto',
            'chat' => static fn (): string => 'Still quiet tonight.',
            'say' => static fn (): bool => true,
            'mindPoisoning' => static fn (): object => $failingMp,
        ]);
        $manager2 = new SceneManager($context, $store2, $reflector2, null, [
            'playthroughActive' => static fn (): bool => true,
            'playthrough' => static fn (): array => ['id' => 'pt-1', 'gamets' => 1000, 'gametm' => 0],
            'nearbyActors' => self::nearbyRows([10 => 'Lydia']),
            'getNpc' => static fn (int $id): array => ['characterId' => $id, 'name' => 'Lydia', 'isDead' => false],
        ]);
        $manager2->arm(['mode' => 'solo', 'actorIds' => [10]]);
        $manager2->send(['text' => 'Think again.']);
        (new SoloWorker($manager2))->run(new WorkerLimits(1, 30000));
        self::assertSame('done', $manager2->status()['pendingSolo']['status']);
        self::assertSame('unavailable', $manager2->status()['pendingSolo']['mindPoisoning']);
    }

    public function testOneHundredCyclesNeverHitJournalFull(): void
    {
        [$context, $manager] = $this->makeConversationRig();
        for ($i = 0; $i < 100; ++$i) {
            $armed = $manager->arm(['mode' => 'pair', 'actorIds' => [12, 13], 'maxTurns' => 1]);
            self::assertTrue($armed['ok']);
            $sent = $manager->send(['speakerCharacterId' => 12, 'listenerCharacterId' => 13, 'text' => "Cycle {$i}"]);
            self::assertTrue($sent['ok']);
            $turn = $context->gameService->turns[$i];
            $manager->onReplyCompleted(new DialogueReplyCompletedEvent("r-{$i}", 'pt-1', null, 12, "Reply {$i}", [], $i, TurnKind::PLUGIN_TURN, $turn['turnId']));
            $ended = $manager->end();
            self::assertTrue($ended['ok']);
        }
        $status = $manager->status();
        self::assertLessThanOrEqual(SceneStore::MAX_RECENT_TURNS, count($status['recentTurns']));
        self::assertLessThanOrEqual(SceneStore::MAX_TRANSCRIPT, $status['transcriptCount']);
    }

    /** @return array{0: TestPluginContext, 1: SceneManager, 2: SceneHooks} */
    private function makeConversationRig(?\Closure $clock = null): array
    {
        $names = [12 => 'Mira', 13 => 'Nils', 14 => 'Talia'];
        $context = new TestPluginContext();
        $store = new SceneStore($context->saveStore());
        $manager = new SceneManager($context, $store, new SoloReflector($context), $clock, [
            'playthroughActive' => static fn (): bool => true,
            'playthrough' => static fn (): array => ['id' => 'pt-1', 'gamets' => 1000, 'gametm' => 0],
            'spectatorEnabled' => static fn (): bool => false,
            'nearbyActors' => self::nearbyRows([12 => 'Mira', 13 => 'Nils', 14 => 'Talia']),
            'getNpc' => static fn (int $id): ?array => isset($names[$id]) ? ['characterId' => $id, 'name' => $names[$id], 'isDead' => false] : null,
        ]);
        $hooks = new SceneHooks($store, static fn (string $chainId, ?string $expectedTurnId): bool => $chainId === 'chain-owned');
        return [$context, $manager, $hooks];
    }

    /** @param array<int, string> $names */
    private static function nearbyRows(array $names): \Closure
    {
        $actors = [];
        foreach ($names as $characterId => $name) {
            $actors[] = ['characterId' => $characterId, 'name' => $name, 'role' => 'present'];
        }
        return static fn (): array => ['eventId' => 1, 'gamets' => 1000, 'actors' => $actors];
    }
}

final class InMemoryPluginStore implements PluginStore
{
    /** @var array<string, mixed> */
    private array $data = [];

    public function get(string $key, mixed $default = null): mixed
    {
        return array_key_exists($key, $this->data) ? $this->data[$key] : $default;
    }

    public function set(string $key, mixed $value): void
    {
        $this->data[$key] = $value;
    }

    public function delete(string $key): bool
    {
        if (!array_key_exists($key, $this->data)) {
            return false;
        }
        unset($this->data[$key]);
        return true;
    }

    public function keys(string $prefix = ''): array
    {
        return array_values(array_filter(array_keys($this->data), static fn (string $k): bool => str_starts_with($k, $prefix)));
    }
}

final class FakeGameService implements GameService
{
    /** @var list<array{turnId: string, speaker: int|string, instruction: string, options: array<string, mixed>}> */
    public array $turns = [];
    public bool $failNext = false;

    public function notify(string $text, array $options = []): bool { return true; }

    public function startTurn(int|string $speaker, string $instruction, array $options = []): string
    {
        if ($this->failNext) {
            $this->failNext = false;
            throw new GameNotConnectedException('No game connected.');
        }
        $turnId = 'turn-' . (count($this->turns) + 1);
        $this->turns[] = compact('turnId', 'speaker', 'instruction', 'options');
        return $turnId;
    }

    public function director(string $instruction, array $characterIds): ?string { return null; }
    public function runAction(int $actorCharacterId, string $action, ?int $targetCharacterId = null, float $value = 0.0, array $arguments = []): string { return ''; }
    public function sendModEvent(string $name, array $json = [], float $num = 0.0, array $options = []): bool { return true; }
    public function beginOverride(int $characterId, string $key, string $value, string $scopeId): bool { return true; }
    public function endOverride(string $scopeId): bool { return true; }
    public function say(int|string $speaker, string $text, array $options = []): bool { return true; }
    public function interrupt(int|string $target = 'all'): bool { return true; }
    public function giveLetter(int|string $from, string $recipient, string $title, string $body, array $options = []): bool { return true; }
}

final class TestPluginContext implements PluginContext
{
    public InMemoryPluginStore $store;
    public FakeGameService $gameService;
    /** @var list<string> */
    public array $wakes = [];

    public function __construct()
    {
        $this->store = new InMemoryPluginStore();
        $this->gameService = new FakeGameService();
    }

    public function id(): string { return Plugin::ID; }
    public function version(): string { return '0.2.0-beta.4'; }
    public function setting(string $name): mixed { return null; }
    public function log(int $level, string $message): void {}
    public function npcData(int $characterId): array { return []; }
    public function setNpcData(int $characterId, array $data): bool { return true; }
    public function globalStore(): PluginStore { return $this->store; }
    public function saveStore(): PluginStore { return $this->store; }
    public function database(): PluginDatabase { throw new LogicException('Not used in unit test.'); }
    public function core(): CoreService { throw new LogicException('Not used in unit test.'); }
    public function llm(): LlmService { throw new LogicException('Not used in unit test.'); }
    public function game(): GameService { return $this->gameService; }
    public function tts(): TtsService { throw new LogicException('Not used in unit test.'); }
    public function stt(): SttService { throw new LogicException('Not used in unit test.'); }
    public function vision(): VisionService { throw new LogicException('Not used in unit test.'); }
    public function wakeWorker(string $name): bool { $this->wakes[] = $name; return true; }
    public function service(string $pluginId, string $name): ?object { return null; }
}

final class TestPluginRegistrar implements PluginRegistrar
{
    /** @var list<string> */
    public array $hooks = [];
    /** @var array<string, WorkerInterface> */
    public array $workers = [];
    /** @var array<string, object> */
    public array $services = [];
    /** @var array<string, callable> */
    public array $routes = [];

    public function __construct(private readonly PluginContext $context)
    {
    }

    public function context(): PluginContext { return $this->context; }
    public function filter(string $hook, callable $handler, int $priority = 100, array $turnKinds = []): void { $this->hooks[] = $hook; }
    public function on(string $hook, callable $handler, int $priority = 100): void { $this->hooks[] = $hook; }
    public function promptSection(string $name, callable $lines, string $after = 'character', int $priority = 100, array $turnKinds = []): void {}
    public function route(string $method, string $pattern, callable $handler): void { $this->routes[strtoupper($method) . ' ' . $pattern] = $handler; }
    public function action(ActionProvider $provider, int $priority = 100): void {}
    public function worker(WorkerInterface $worker): void { $this->workers[$worker->name()] = $worker; }
    public function service(string $name, object $service): void { $this->services[$name] = $service; }
}
