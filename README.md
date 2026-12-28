# Private Conversation (CHIM 4)

**Part of the World of Drama-Llama.** Stage private Solo reflections or bounded Pair, Group, and Free conversations among nearby NPCs in **CHIM 4**—with a lighter clipboard and fewer surprises.

![Two travelers speaking quietly in an inn, with an emo llama portrait on the hanging banner behind them.](CHIM/Plugins/private-conversation/assets/cover.jpg)

**Current release: `v0.2.0-beta.1` (CHIM 4, plugin API `^1.0.0`).**

> **Using Legacy CHIM?** Stay on [CHIM-PrivateConversation (`0.1.25`)](https://github.com/Francisco-boop-001/CHIM-PrivateConversation/releases/tag/private_conversation-v0.1.25). This repository is the dedicated CHIM 4 native plugin line so CHIM 4’s Plugin Browser and Legacy CHIM’s updater stay out of each other’s way.

## Install

Download `private-conversation-0.2.0-beta.1.zip` from the [latest release](https://github.com/Francisco-boop-001/CHIM4-PrivateConversation/releases/latest) and choose one route:

- **MO2 (recommended):** install the ZIP directly. It places `CHIM/Plugins/private-conversation/` under `Data/`. When Skyrim connects, `chim.dll` auto-syncs the server half to CHIM and PrismaUI loads the in-game panel directly from `Data/`.
- **Server-only (web UI testing):** copy the inner `CHIM/Plugins/private-conversation/` folder into your CHIM server’s `plugins/` folder, then run **Scan Server Folder** and enable **Private Conversation** in **Server Plugins**. The web panel lives at `/ui/plugin/private-conversation/web/`. The in-game PrismaUI panel still needs the folder in `Data/`.

Keep one active copy. Do not install Legacy `0.1.25` into a CHIM 4 server.

## Modes

| Mode | Cast | What PCV does |
| --- | --- | --- |
| **Solo** | 1 nearby NPC | Queues a waking first-person reflection via the `solo-fixed-say` worker (`llm()->chat()` + `game()->say(..., ['voice' => true])`). The Player is not addressed, and no Director model is required. |
| **Pair** | 2 nearby NPCs | Uses native full plugin turns (`rechat: false`). One send starts an automatic alternating exchange up to **Turns per send** (default `4`, configurable `1–8`). |
| **Group** | 3–4 nearby NPCs | Round-robin automatic rotation across the cast up to **Turns per send** (default `1`, configurable `1–8`). |
| **Free** | 2–6 nearby NPCs | Round-robin rotation across your chosen cast up to **Turns per send** (default `1`, configurable `1–8`). |

- **Options:** **Include me in the scene** (off in Solo), **Bystanders** (`exclude` or `silent`), **Turn length** (`short` / `normal` / `long`), **Allow CHIM actions** (off by default), and an optional **Scene card**.
- **Controls & cleanup:** **Pause**, **Resume**, **End scene**, ordinary player speech, and save loads stop future automatic turns. Pending Solo reflections cancel on **Pause** and re-check state right before `game()->say()` so a reflection that finishes generating after **Pause** or **End** stays quiet.
- **No session cap:** Bounded ring buffers (`transcript` ≤ 16, `recentTurns` ≤ 10, `recentRequestIds` ≤ 16) replace the old 63-operation limit. Stale turn/worker claims expire automatically (`150s` / `90s`).
- **Duplicate guard:** Each send attaches a `requestId`; a retried POST returns `duplicate: true` instead of firing the same line twice.

## Optional Mind Poisoning integration

If [**Mind Poisoning `0.2.0-beta.1`**](https://github.com/Francisco-boop-001/CHIM-MindPoisoning/releases/tag/mind_poisoning-v0.2.0-beta.1) is installed and enabled (`"suggests": {"mind-poisoning": "^0.2.0-beta.1"}`), PCV passes each spoken Solo reflection to `reflection->evaluateReflection(...)` right after `game()->say()` succeeds—no Director Mode required. If Mind Poisoning is absent, disabled, or throws, Solo speech still finishes normally.

## Practical limits

- **Player Spectator:** Pair, Group, and Free use full native turns and require CHIM global **Player Spectator** (`player.spectator`) turned off. Solo does not need it.
- **Audio & memory:** “Private” scopes the current request context, not physical reality. Nearby actors hear in-game audio normally, and CHIM’s usual memory/witness rules apply.
- **Actions & cancellation:** Action hiding stays within CHIM’s 128-name `withoutActions()` budget; dynamic or overflow actions can remain. Already-queued speech cannot be cancelled by PCV.
- **Evidence boundary:** Verified offline against CHIM `v4.0.0-beta.1` (`1e383fb08b04a4d407d379f0a9a3d286f72ba746`): LF-only UTF-8, PHP 8.4 lint, real `ManifestReader`, PHPUnit (`13/13`), Node UI tests (`2/2`), and deterministic archive verification (`13` members). Live Skyrim LLM, TTS, and playback testing is still in progress.

## Build & test

```powershell
python tools/package.py build --output-dir dist
node --test tests/ui_test.cjs
```

Maintained by [Francisco](https://github.com/Francisco-boop-001) for [CHIM by Dwemer Dynamics](https://github.com/Dwemer-Dynamics/CHIM). The llama brought a lighter clipboard.
