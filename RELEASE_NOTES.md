**[Download private-conversation-0.2.0-beta.3.zip](https://github.com/Francisco-boop-001/CHIM4-PrivateConversation/releases/download/v0.2.0-beta.3/private-conversation-0.2.0-beta.3.zip)** · [Illustrated player guide](https://github.com/Francisco-boop-001/CHIM4-PrivateConversation/blob/v0.2.0-beta.3/README.md#play-your-first-scene)

I built an eavesdropping plugin that sometimes required you to walk into the room and announce yourself. My career in espionage has been mercifully brief.

### Try it without saying a word

Stand near two NPCs that CHIM already knows. Open **Plugins → Private Conversation** or click **Refresh** if the panel is open. Look for their names under **Nearby NPCs**. You can do this after travelling or getting cornered by the Courier. He’s had his turn.

For a private exchange, turn **Player Spectator** off in CHIM, choose **Pair**, leave **Include me in the scene** unchecked and select both NPCs. Click **Arm scene**. Pick the speaker and listener, enter a direction and click **Start exchange** once.

> Ask why the innkeeper just handed you the key to a room you checked out of three years ago.

**Arm scene** checks who’s still nearby. **Refresh** updates the list and status. Neither starts dialogue.

### Install once

Install the linked ZIP directly in MO2. Replace the previous CHIM 4 copy, enable it in the left pane and launch Skyrim through SKSE. Load your save and let CHIM connect. The checksum files and GitHub source archives can stay right where they are.

Requires CHIM 4, plugin API 1.x and PHP 8.4.1 or later in the 8.x series. [Legacy CHIM players should use PCV 0.1.25](https://github.com/Francisco-boop-001/CHIM-PrivateConversation/releases/tag/private_conversation-v0.1.25).

### If the chair looks empty

- Keep Skyrim unpaused and in focus, move closer and click **Refresh**. PCV checks up to 20 nearby candidates. It skips unloaded actors and anyone CHIM can’t identify reliably.
- If the game can’t answer, PCV can use recent sightings for up to five in-game minutes. A successful empty scan clears the list. A party roster is a terrible seating chart.
- This build was checked offline. The game’s scan has been observed on CHIM 4.0.3. The complete plugin still needs an in-game check on this version.

**ZIP SHA-256** `aaddefdffe82919c57d49de572f1e25b4c4820b4fa89cee475b53f0c970dc460`
