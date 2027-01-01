**[Download private-conversation-0.2.0-beta.4.zip](https://github.com/Francisco-boop-001/CHIM4-PrivateConversation/releases/download/v0.2.0-beta.4/private-conversation-0.2.0-beta.4.zip)** · [Illustrated player guide](https://github.com/Francisco-boop-001/CHIM4-PrivateConversation/blob/v0.2.0-beta.4/README.md#play-your-first-scene)

One NPC took 154 seconds to answer. I’d given them 150. Apparently my contribution to natural conversation was a stopwatch and the manners of a debt collector.

### When somebody takes their sweet time

In **Pair**, **Group** and **Free**, PCV now allows five minutes per turn. If CHIM switches models or takes a while to voice a long answer, give it a moment. **Refresh** checks progress without sending your direction again. CHIM can still report a failure sooner.

If PCV times out, the automatic exchange stops. A late answer can still fill its original place in **Conversation** while the scene is open and the turn is still in the recent list. Refresh to check. PCV won’t launch another reply behind your back. Once you know what they actually said, give the next direction yourself.

**CHIM completed · playback unconfirmed** means CHIM handed off a reply. You remain the department’s sole accredited witness to whether your speakers made a noise.

### Install once

Install the ZIP above directly in MO2. Replace the previous CHIM 4 copy, enable it in the left pane and launch Skyrim through SKSE. Load your save, let CHIM connect and open **Plugins → Private Conversation**. The two checksum files are optional. Leave GitHub’s source archives alone unless you’ve developed a worrying interest in PHP.

Requires CHIM 4, plugin API 1.x and PHP 8.4.1 or later in the 8.x series. [Legacy CHIM players can get PCV 0.1.25 here](https://github.com/Francisco-boop-001/CHIM-PrivateConversation/releases/tag/private_conversation-v0.1.25).

Verified offline with simulated delays and CHIM callbacks. This build still needs an in-game check.

**ZIP SHA-256** `18be18177d6f9723412a0d75fe035586311a3cdbb2ae4b7a31b9e7cfd1f27813`
