<?php
declare(strict_types=1);

namespace PrivateConversation;

use Chim\Managers\GameRpc\GameRpcClient;
use Chim\Managers\PluginManager\Api\PluginContext;
use ReflectionClass;
use RuntimeException;
use Throwable;

final class LiveNearby
{
    private const PLAYER_RID = '00000014';
    private const RADIUS = 4096;
    private const LIMIT = 20;
    private const TIMEOUT_MS = 1500;

    /** @return list<array{characterId: int, role: 'present', profile: array<string, mixed>}>|null */
    public static function rows(PluginContext $context): ?array
    {
        try {
            $reply = self::client()->call('bgl.nearby.get', [
                'actor' => ['rid' => self::PLAYER_RID],
                'radius' => self::RADIUS,
                'limit' => self::LIMIT,
            ], self::TIMEOUT_MS);

            return self::fromReply($reply, static fn (string $rid): ?array => $context->core()->npcs()->byRid($rid));
        } catch (Throwable) {
            return null;
        }
    }

    /** @param callable(string): ?array $lookup @return list<array{characterId: int, role: 'present', profile: array<string, mixed>}>|null */
    public static function fromReply(array $reply, callable $lookup): ?array
    {
        if (!is_array($reply['actor'] ?? null)
            || ($reply['actor']['rid'] ?? null) !== self::PLAYER_RID
            || !is_array($reply['nearby'] ?? null)
            || !array_is_list($reply['nearby'])) {
            return null;
        }

        $actors = [];
        foreach ($reply['nearby'] as $entry) {
            if (!is_array($entry)
                || ($entry['loaded'] ?? null) !== true
                || ($entry['dead'] ?? false) !== false
                || !is_string($entry['rid'] ?? null)
                || preg_match('/^[0-9A-F]{8}$/iD', $entry['rid']) !== 1
                || (!is_int($entry['distance'] ?? null) && !is_float($entry['distance'] ?? null))
                || !is_finite((float) $entry['distance'])
                || $entry['distance'] < 0) {
                continue;
            }

            try {
                $profile = $lookup(strtoupper($entry['rid']));
            } catch (Throwable) {
                continue;
            }
            if (!is_array($profile)) {
                continue;
            }
            $characterId = $profile['characterId'] ?? null;
            if (!is_int($characterId) || $characterId < 1 || ($profile['isDead'] ?? null) !== false) {
                continue;
            }

            if (!isset($actors[$characterId]) || $entry['distance'] < $actors[$characterId]['distance']) {
                $actors[$characterId] = [
                    'distance' => (float) $entry['distance'],
                    'row' => ['characterId' => $characterId, 'role' => 'present', 'profile' => $profile],
                ];
            }
        }

        uasort($actors, static fn (array $left, array $right): int => $left['distance'] <=> $right['distance']);

        return array_values(array_column($actors, 'row'));
    }

    private static function client(): GameRpcClient
    {
        $source = (new ReflectionClass(GameRpcClient::class))->getFileName();
        if (!is_string($source)) {
            throw new RuntimeException('Could not locate CHIM GameRpcClient.');
        }

        $configFile = dirname($source, 3) . '/config/config.inc.php';
        if (!is_file($configFile)) {
            throw new RuntimeException('CHIM config/config.inc.php is unavailable.');
        }

        $config = require $configFile;
        if (!is_array($config)) {
            throw new RuntimeException('CHIM config/config.inc.php did not return an array.');
        }

        return GameRpcClient::fromConfig($config);
    }
}
