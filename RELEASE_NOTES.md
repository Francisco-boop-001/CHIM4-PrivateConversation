**[Download private-conversation-0.2.0-beta.2.zip](https://github.com/Francisco-boop-001/CHIM4-PrivateConversation/releases/download/v0.2.0-beta.2/private-conversation-0.2.0-beta.2.zip)** · [Illustrated player guide](https://github.com/Francisco-boop-001/CHIM4-PrivateConversation/blob/v0.2.0-beta.2/README.md#play-your-first-scene)

I gave two NPCs a private table at the Winking Skeever, then gave you a window so small you needed to pull up a chair between them. I have since discovered the rest of the screen.

Choose a nearby cast, set the first speaker and listener, then watch the exchange beside the next direction. Use **Solo** for one spoken reflection, **Pair** for two people with unfinished business, **Group** for three or four, or **Free** for up to six people who are about to acquire some.

### Install once

Install the linked ZIP directly in MO2. Replace the previous CHIM 4 copy if you have one, enable it in the left pane and launch Skyrim through SKSE. Let CHIM connect, then choose **Plugins → Private Conversation → Open** in game. The checksum files and GitHub source archives can stay right where they are.

Requires CHIM 4, plugin API 1.x and PHP 8.4.1 or later in the 8.x series. [Legacy CHIM players should use PCV 0.1.25](https://github.com/Francisco-boop-001/CHIM-PrivateConversation/releases/tag/private_conversation-v0.1.25).

### Try it in an inn

Turn CHIM’s **Player Spectator** off. Pick **Pair**, leave **Include me in the scene** unchecked, select two NPCs and click **Arm scene**. Choose the speaker and listener, give them this direction and click **Start exchange** once.

> The first speaker asks why the other paid for two rooms, requested three keys and told the innkeeper they had never met.

**Arm** waits for your direction. **Refresh** checks what happened. Clicking **Send** again is how you get a second performance.

### When Skyrim goes quiet

- If the cast disappears after travelling, try **Refresh**. PCV can recover recent sightings in the same location. Being on the payroll in another hold doesn’t count.
- If the game doesn’t answer, focus Skyrim, unpause it and check the connection. Use the in-game panel if switching windows pauses your game.
- **CHIM completed** means the turn was processed. Playback can still fail. When CHIM reports `not_played`, PCV excludes that turn from the scene transcript. Queued audio can’t be recalled.

Private scenes still use ordinary game audio and CHIM’s memory rules. Disabling actions covers the six reported late offers within CHIM’s 128-name limit. Other plugins may still contribute descriptive text.

The previous build demonstrated live NPC-to-NPC dialogue on CHIM 4.0.3. This update passed offline PHP, UI and layout checks. A live playthrough on this exact build is still due.

**ZIP SHA-256** `10e8fb7cf4a67ab8394873448df3f7b545d900226eebf81cc0dd28ec82c6c7e5`
