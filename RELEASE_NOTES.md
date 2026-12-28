# v0.2.0-beta.1 — Private Conversation (CHIM 4 BETA) — New engine, lighter clipboard

Pick a cast for a Pair, Group, or Free scene—or let one NPC think aloud without turning the Dragonborn into a mandatory listener. This release targets **CHIM 4 (`v4.0.0-beta.1`, plugin API `^1.0.0`)** and lives in its own CHIM 4 repository so Legacy CHIM’s updater stays untouched.

> **Using Legacy CHIM?** Stay on [Private Conversation `0.1.25`](https://github.com/Francisco-boop-001/CHIM-PrivateConversation/releases/tag/private_conversation-v0.1.25).

## Requirements

- **CHIM 4** with **plugin API `1.x`** (tested against `v4.0.0-beta.1` / `1e383fb08b04a4d407d379f0a9a3d286f72ba746`).
- **PHP `^8.4.1`** on the CHIM server.

## Install

Download [`private-conversation-0.2.0-beta.1.zip`](https://github.com/Francisco-boop-001/CHIM4-PrivateConversation/releases/download/v0.2.0-beta.1/private-conversation-0.2.0-beta.1.zip) from this release (checksums in `SHA256SUMS.txt` and `private-conversation-0.2.0-beta.1.zip.sources.sha256`):

- **MO2 (recommended):** install the ZIP directly. It places `CHIM/Plugins/private-conversation/` under `Data/`. When Skyrim connects, `chim.dll` auto-syncs the server half and PrismaUI loads the in-game panel directly from `Data/`.
- **Server-only (web UI testing):** copy the inner `CHIM/Plugins/private-conversation/` folder into your CHIM server’s `plugins/` folder, then click **Scan Server Folder** and enable **Private Conversation** in **Server Plugins**. Open `/ui/plugin/private-conversation/web/` for the web panel.

Keep one active copy. Do not install Legacy `0.1.25` into a CHIM 4 server.

## What’s inside

| Mode | Setup | What PCV does |
| --- | --- | --- |
| **Solo** | Choose one nearby NPC. | Queues one waking self-reflection through the `solo-fixed-say` worker (`llm()->chat()` + `game()->say(..., ['voice' => true])`). The Player is not a dialogue partner, and no Director model is required. |
| **Pair** | Choose two nearby NPCs. | Uses native full plugin turns (`rechat: false`). One send starts an automatic alternating exchange up to **Turns per send** (default 4, configurable 1–8). |
| **Group** | Choose three or four nearby NPCs. | Round-robin automatic rotation across the cast up to **Turns per send** (default 1, configurable 1–8). |
| **Free** | Choose two to six nearby NPCs. | Round-robin rotation across your chosen cast up to **Turns per send** (default 1, configurable 1–8). |

- **Shared in-game & web UI:** Works inside Skyrim’s PrismaUI **Plugins** window (`ingame/index.html`) and in CHIM’s web shell (`/ui/plugin/private-conversation/web/`).
- **Scene options:** **Include me in the scene** (off in Solo), **Bystanders** (`exclude` or `silent`), **Turn length** (`short` / `normal` / `long`), **Allow CHIM actions** (off by default), and optional **Scene card**.
- **Controls & cleanup:** **Pause**, **Resume**, **End scene**, ordinary player speech, and save loads stop future automatic turns. Pending Solo reflections cancel on **Pause** and re-check state right before `game()->say()` so a reflection that finishes generating after **Pause** or **End** stays quiet.
- **No session ceiling & duplicate guard:** Bounded ring buffers (`transcript` ≤ 16, `recentTurns` ≤ 10, `recentRequestIds` ≤ 16), automatic stale claim expiry (`150s` / `90s`), and `requestId` deduplication so retries don’t double-speak.
- **Optional Mind Poisoning pairing:** Pairs with [**Mind Poisoning `0.2.0-beta.1`**](https://github.com/Francisco-boop-001/CHIM-MindPoisoning/releases/tag/mind_poisoning-v0.2.0-beta.1) via `"suggests": {"mind-poisoning": "^0.2.0-beta.1"}`, handing each spoken Solo reflection to `reflection->evaluateReflection(...)` right after `game()->say()` succeeds—no Director Mode required. Graceful fallback if absent, disabled, or throwing.

## Limits & verification status

- **Player Spectator:** Pair, Group, and Free require CHIM global **Player Spectator** (`player.spectator`) turned off. Solo does not need it.
- **Audio & memory:** “Private” scopes the current request context, not physical reality. Nearby actors hear in-game audio normally, and CHIM’s normal memory/witness rules apply.
- **Actions & cancellation:** Action hiding uses CHIM’s 128-name `withoutActions()` budget; dynamic or overflow actions can remain. Already-queued speech cannot be cancelled by PCV.
- **Department:** Compatibility with the unreleased Department CHIM 4 candidate is left to Department’s author to align with this simplified API.
- **Evidence boundary:** Verified offline against CHIM `v4.0.0-beta.1`: LF-only UTF-8, PHP 8.4.29 lint (7/7), real `ManifestReader` (including `image`, `homepage`, `suggests`), PHPUnit (`13/13`, 415+ assertions), Node UI tests (`2/2`), and deterministic archive verification (`13` members). Live CHIM 4 + Skyrim LLM, TTS, and audible playback testing is next—this beta has not been played in-game yet.

The llama brought a lighter clipboard. Now let’s see how it behaves on opening night.
