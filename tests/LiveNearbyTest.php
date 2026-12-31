<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use PrivateConversation\LiveNearby;

require_once dirname(__DIR__) . '/CHIM/Plugins/private-conversation/src/LiveNearby.php';

final class LiveNearbyTest extends TestCase
{
    public function testProjectsNearestRegisteredActorsByExactRidAndSkipsUnresolvedOrUnsafeRows(): void
    {
        $profiles = [
            'FEA09820' => ['characterId' => 820, 'name' => 'ESL NPC', 'isDead' => false],
            'FF001541' => ['characterId' => 1541, 'name' => 'Dynamic NPC', 'isDead' => false],
            'FEA09822' => ['characterId' => 822, 'name' => 'Dead NPC', 'isDead' => true],
        ];
        $lookedUp = [];
        $reply = [
            'actor' => ['rid' => '00000014'],
            'nearby' => [
                ['rid' => 'FEA09820', 'distance' => 700, 'loaded' => true],
                ['rid' => 'FEA09821', 'distance' => 150, 'loaded' => true],
                ['rid' => 'FF001541', 'distance' => 300, 'loaded' => true],
                ['rid' => 'fea09820', 'distance' => 100, 'loaded' => true],
                ['rid' => 'FEA09823', 'distance' => 50, 'loaded' => false],
                ['rid' => 'FEA09824', 'distance' => 60, 'loaded' => true, 'dead' => true],
                ['rid' => 'FEA09822', 'distance' => 80, 'loaded' => true],
            ],
        ];

        $rows = LiveNearby::fromReply($reply, static function (string $rid) use (&$lookedUp, $profiles): ?array {
            $lookedUp[] = $rid;
            return $profiles[$rid] ?? null;
        });

        self::assertCount(5, $lookedUp);
        foreach (['FEA09820', 'FEA09821', 'FF001541', 'FEA09822'] as $rid) {
            self::assertContains($rid, $lookedUp);
        }
        self::assertNotContains('FEA09823', $lookedUp);
        self::assertNotContains('FEA09824', $lookedUp);
        self::assertSame([
            ['characterId' => 820, 'role' => 'present', 'profile' => $profiles['FEA09820']],
            ['characterId' => 1541, 'role' => 'present', 'profile' => $profiles['FF001541']],
        ], $rows);
    }

    public function testValidEmptyNearbyListIsAuthoritative(): void
    {
        $rows = LiveNearby::fromReply(['actor' => ['rid' => '00000014'], 'nearby' => []], static fn (string $rid): ?array => null);

        self::assertSame([], $rows);
    }

    public function testMismatchedOrMalformedReplyIsUnavailableWithoutResolvingRows(): void
    {
        $lookups = 0;
        $lookup = static function (string $rid) use (&$lookups): ?array {
            $lookups++;
            return null;
        };

        self::assertNull(LiveNearby::fromReply(['actor' => ['rid' => '00000015'], 'nearby' => []], $lookup));
        self::assertNull(LiveNearby::fromReply(['actor' => ['rid' => '00000014'], 'nearby' => ['unexpected' => 'not-a-list']], $lookup));
        self::assertSame(0, $lookups);
    }

    public function testOneProfileLookupFailureDoesNotDiscardTheSuccessfulLiveScan(): void
    {
        $reply = [
            'actor' => ['rid' => '00000014'],
            'nearby' => [
                ['rid' => 'FEA09820', 'distance' => 100, 'loaded' => true],
                ['rid' => 'FF001541', 'distance' => 200, 'loaded' => true],
            ],
        ];

        $rows = LiveNearby::fromReply($reply, static function (string $rid): ?array {
            if ($rid === 'FEA09820') {
                throw new RuntimeException('A single profile read failed.');
            }
            return ['characterId' => 1541, 'name' => 'Dynamic NPC', 'isDead' => false];
        });

        self::assertSame([
            ['characterId' => 1541, 'role' => 'present', 'profile' => ['characterId' => 1541, 'name' => 'Dynamic NPC', 'isDead' => false]],
        ], $rows);
    }
}
