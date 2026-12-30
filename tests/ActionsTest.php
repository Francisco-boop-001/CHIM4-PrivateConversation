<?php
declare(strict_types=1);

require_once __DIR__ . '/PrivateConversationTest.php';

use Chim\Managers\PluginManager\Api\ActionProvider;
use Chim\Managers\PluginManager\Api\Hooks;
use Chim\Managers\PluginManager\Api\Payload\ContextSectionsPayload;
use Chim\Managers\PluginManager\Api\PluginContext;
use Chim\Managers\PluginManager\Api\PluginRegistrar;
use Chim\Managers\PluginManager\Api\TurnKind;
use Chim\Workers\WorkerInterface;
use PHPUnit\Framework\TestCase;
use PrivateConversation\Plugin;
use PrivateConversation\SceneHooks;
use PrivateConversation\SceneStore;

final class ActionsTest extends TestCase
{
    public function testContextFilterRunsAfterDefaultPriorityActionProviders(): void
    {
        $context = new TestPluginContext();
        $registrar = new ActionsTestRegistrar($context);

        (new Plugin())->register($registrar);

        $filters = array_values(array_filter(
            $registrar->filters,
            static fn (array $filter): bool => $filter['hook'] === Hooks::DIALOGUE_CONTEXT_SECTIONS
        ));
        self::assertCount(1, $filters);
        self::assertSame(PHP_INT_MAX, $filters[0]['priority']);
        self::assertSame([TurnKind::PLUGIN_TURN], $filters[0]['turnKinds']);
    }

    public function testLateAndKnownPostHookOffersAreHiddenOnlyForActionDisabledPcvTurns(): void
    {
        $hooks = $this->activeScene(false);
        $payload = $this->payload();
        $payload = $payload->withSection('actions', [['name' => 'LatePluginAction', 'description' => 'late offer']]);

        $filtered = $hooks->onContextSections($payload);

        self::assertContains('LatePluginAction', $filtered->hiddenActions());
        foreach (['StartMassage', 'Kiss', 'Hug', 'HoldHands', 'PutOnClothes', 'RefuseSex'] as $name) {
            self::assertNotContains($name, array_column($payload->sections['actions'], 'name'));
            self::assertContains($name, $filtered->hiddenActions());
        }
    }

    public function testBuiltinsAndKnownContentOffersUseTheHiddenActionBudgetBeforeOtherOffers(): void
    {
        $hooks = $this->activeScene(false);
        $existing = array_map(static fn (int $id): string => 'ExistingAction' . $id, range(1, 112));
        $payload = $this->payload()->withoutActions($existing);
        $payload = $payload->withSection('actions', [['name' => 'LatePluginAction', 'description' => 'late offer']]);

        $filtered = $hooks->onContextSections($payload);

        self::assertCount(128, $filtered->hiddenActions());
        foreach ([
            'travel_to', 'go_through', 'move_to', 'pick_up_item', 'set_pace', 'take_held_item', 'attack', 'brawl',
            'surrender', 'vampire_feed', 'StartMassage', 'Kiss', 'Hug', 'HoldHands', 'PutOnClothes', 'RefuseSex',
        ] as $name) {
            self::assertContains($name, $filtered->hiddenActions());
        }
        self::assertNotContains('LatePluginAction', $filtered->hiddenActions());
    }

    public function testActionEnabledAndUnrelatedTurnsKeepTheirActionOffers(): void
    {
        $enabledHooks = $this->activeScene(true);
        $payload = $this->payload()->withSection('actions', [['name' => 'LatePluginAction', 'description' => 'late offer']]);
        $enabled = $enabledHooks->onContextSections($payload);
        self::assertSame([], $enabled->hiddenActions());
        self::assertSame($payload->sections['actions'], $enabled->sections['actions']);

        $disabledHooks = $this->activeScene(false);
        $ordinary = new ContextSectionsPayload('pt-1', 12, 100, null, $payload->sections, npcName: 'Mira', turnKind: TurnKind::PLAYER);
        self::assertSame($ordinary, $disabledHooks->onContextSections($ordinary));

        $otherNpc = new ContextSectionsPayload('pt-1', 14, 100, null, $payload->sections, npcName: 'Talia', turnKind: TurnKind::PLUGIN_TURN);
        self::assertSame($otherNpc, $disabledHooks->onContextSections($otherNpc));
    }

    private function activeScene(bool $allowActions): SceneHooks
    {
        $store = new SceneStore(new InMemoryPluginStore());
        $store->save([
            'phase' => 'armed',
            'scene' => [
                'id' => 'scene-test',
                'mode' => 'pair',
                'actors' => [
                    ['characterId' => 12, 'name' => 'Mira'],
                    ['characterId' => 13, 'name' => 'Nils'],
                ],
                'includePlayer' => false,
                'bystanders' => 'exclude',
                'allowActions' => $allowActions,
                'turnLength' => 'short',
                'sceneCard' => '',
            ],
            'activeTurn' => [
                'turnId' => 'turn-test',
                'marker' => 'abcdef123456',
                'sceneId' => 'scene-test',
                'speakerId' => 12,
                'speakerName' => 'Mira',
                'listenerId' => 13,
                'listenerName' => 'Nils',
                'autoRemaining' => 0,
                'turnNumber' => 1,
                'maxTurns' => 1,
                'startedAt' => time(),
            ],
            'transcript' => [],
            'recentTurns' => [],
            'recentRequestIds' => [],
        ]);

        return new SceneHooks($store);
    }

    private function payload(): ContextSectionsPayload
    {
        return new ContextSectionsPayload('pt-1', 12, 100, null, [], npcName: 'Mira', turnKind: TurnKind::PLUGIN_TURN);
    }
}

final class ActionsTestRegistrar implements PluginRegistrar
{
    /** @var list<array{hook: string, handler: callable, priority: int, turnKinds: list<string>}> */
    public array $filters = [];

    public function __construct(private readonly PluginContext $pluginContext)
    {
    }

    public function context(): PluginContext { return $this->pluginContext; }
    public function filter(string $hook, callable $handler, int $priority = 100, array $turnKinds = []): void
    {
        $this->filters[] = compact('hook', 'handler', 'priority', 'turnKinds');
    }
    public function on(string $hook, callable $handler, int $priority = 100): void {}
    public function promptSection(string $name, callable $lines, string $after = 'character', int $priority = 100, array $turnKinds = []): void {}
    public function route(string $method, string $pattern, callable $handler): void {}
    public function action(ActionProvider $provider, int $priority = 100): void {}
    public function worker(WorkerInterface $worker): void {}
    public function service(string $name, object $service): void {}
}
