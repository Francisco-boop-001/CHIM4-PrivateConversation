# Private Conversation for CHIM 4

**[Download the MO2 ZIP · v0.2.0-beta.4](https://github.com/Francisco-boop-001/CHIM4-PrivateConversation/releases/download/v0.2.0-beta.4/private-conversation-0.2.0-beta.4.zip)** · [Install](#install) · [Play your first scene](#play-your-first-scene) · [Why is everyone staring at me](#why-is-everyone-staring-at-me)

*Part of the World of Drama-Llama.*

I asked two people in a pub to have a private conversation. They both turned to me and waited for instructions. In fairness, I had installed several gigabytes of software specifically to make them do that.

**Private Conversation** lets you choose which nearby NPCs talk, who speaks first, and whether you’re part of the exchange. Listen in, join the argument, or give one NPC a quiet moment to reconsider the spectacularly poor decisions that brought them into your employ.

![Two travelers sharing a secret at an inn, under the watchful eye of the Drama-Llama.](CHIM/Plugins/private-conversation/assets/cover.jpg)

## Install

You need **CHIM 4** on the game and server, plugin API 1.x and PHP 8.4.1 or later in the 8.x series. Get ordinary CHIM dialogue working first. If you use **Legacy CHIM**, [take the 0.1.25 exit here](https://github.com/Francisco-boop-001/CHIM-PrivateConversation/releases/tag/private_conversation-v0.1.25).

### MO2 and the in-game panel

1. Download **[private-conversation-0.2.0-beta.4.zip](https://github.com/Francisco-boop-001/CHIM4-PrivateConversation/releases/download/v0.2.0-beta.4/private-conversation-0.2.0-beta.4.zip)**. That’s the entire shopping list. The two checksum files are for verification. GitHub’s *Source code* archives are for people who enjoy reading PHP. I’m told there are dozens of us.
2. In Mod Organizer 2, use **Install a new mod from an archive**, select the ZIP as downloaded and enable it in the left pane. Upgrading? Replace the old PCV copy. Keep one active copy.
3. Launch Skyrim through SKSE in MO2. Load your save and let CHIM connect. CHIM syncs the plugin to the server. There’s no ESP to tick and no second package to install.
4. In CHIM’s in-game **Plugins** window, find **Private Conversation** and choose **Open**. If it’s missing, check **Settings → Tools → Server Plugins** in CHIM’s web interface. Look for **Enabled** and check **Problems** if it isn’t.

<details>
<summary>Server-only installation for the web panel</summary>

Use this route only if you want the web panel without the in-game files. Extract the inner `CHIM/Plugins/private-conversation/` folder into your CHIM server’s `plugins/` directory. You should end up with `plugins/private-conversation/plugin.json`. In **Server Plugins**, choose **Scan Server Folder**, enable **Private Conversation** and click **Open**.

PrismaUI loads its page from the game’s `Data/CHIM/Plugins/private-conversation/ingame/` folder. A server-only install cannot supply it. The web panel still needs a connected, responsive game to start a conversation.

</details>

## Play your first scene

Take two CHIM NPCs to an inn. Open **Private Conversation** and look under **Nearby NPCs**. If you already had the panel open, click **Refresh**. You can keep your mouth shut. I finally taught my eavesdropping plugin why that might be useful.

I’ll use Twilla and Bruce. Substitute the names you see in the list. Bringing your own billionaire is optional.

1. Turn **Player Spectator** off in CHIM for Pair, Group or Free. To eavesdrop, leave **Include me in the scene** unchecked here in PCV. Yes, those are two different switches. I made this thing and still have to check which one I mean.
2. Pick **Pair**, select both NPCs, choose **Exclude from turn context** for bystanders and leave **Allow CHIM actions** off. Try **4** turns and **Short** replies.
3. Give the **Scene card** a setting that should stay true across the exchange. Try *A quiet table at the Winking Skeever. Twilla has been watching the door.*
4. Click **Arm scene**. This sets the cast. **Nobody speaks yet.**

![Example setup with two nearby NPCs selected and the player excluded.](docs/pcv-setup.png)

5. Pick **Twilla** as **Speaker** and **Bruce** as **Listener**. In **Direction for the NPC**, enter the opening beat.

   > Twilla notices Bruce picked the only seat with a view of both exits. She asks who he’s hoping to avoid.

6. Click **Start exchange (4 turns)** once. The opening reply counts as turn one. Watch **Conversation** for the latest line at the top. If they’re on a roll, give them another direction when the panel says **Ready**.

![Example conversation with recent replies on the left and the next direction on the right.](docs/pcv-conversation.png)

*Both previews use the actual panel with sample dialogue and a simulated CHIM connection.*

Give them a reason to talk and leave the answer open. “She asks who he’s avoiding” gives Bruce a choice. “Bruce confesses, apologizes and promises to change” gives him a screenplay and me another support ticket.

## Choose your level of interference

| Mode | NPCs | What one send does |
| --- | --- | --- |
| **Solo** | 1 | The NPC thinks aloud once. Click **Reflect aloud**. The player stays out of the scene. |
| **Pair** | 2 | The two take turns. The default is up to four replies. |
| **Group** | 3–4 | Choose the opening speaker and listener. PCV rotates through the cast if you request more turns. |
| **Free** | 2–6 | Same rotation, wider choice of cast size. You still pick the people. The entire inn doesn’t get a vote. |

Group and Free default to one reply. **Turns per send** offers 1, 2, 3, 4, 6 or 8. Choose **1** to direct each beat yourself. **Turn length** guides the model. A long reply can take longer to voice.

### Let one NPC think aloud

Choose **Solo**, select one NPC and arm the scene. No Director model or Player Spectator change is required. Try giving the character a decision to make.

> Elsa trusted Bruce Wayne with the location of her safe house. He admitted selling it. Alone, she weighs whether she would trust him with another secret. What will she do differently tomorrow?

Solo is audible. A compatible **Mind Poisoning** installation can evaluate the reflection after CHIM accepts the line for speech. An opinion can stay exactly where it was. Apparently people are allowed to disagree with my prompts.

### Join in or stay out

- **Include me off** makes your text a direction for the NPC, up to 2,000 characters. The selected NPC delivers the line in their own words.
- **Include me on** makes your text your character’s own words, up to 1,000 characters. Choose **You (Player)** as listener if you want the NPC to answer you and stop there. Pick another NPC as listener to start an exchange between them.
- **Present, silent** keeps bystanders in the background and asks the model to leave them out of the dialogue. **Exclude from turn context** removes the usual nearby cast information from PCV’s turn.
- **Allow CHIM actions** is off by default. Turn it on if you want eligible actions offered. CHIM and the action provider still decide what’s possible.

**Private means who takes part in this exchange.** The inn still has ears. PCV doesn’t soundproof Skyrim, erase memories, silence unrelated CHIM activity or remove every mention of you from a character’s past.

### Interfere responsibly

**Pause** stops future automatic replies. **Resume** lets you send the next direction. It won’t replay the interrupted exchange. Speaking through ordinary CHIM input also stops further automatic turns. **New setup** opens a draft. When idle, **Replace scene** starts a fresh scene with the new settings. **End scene** clears the current scene. Loading a save resets PCV. Audio already queued can still play.

## Why is everyone staring at me?

| What you see | What to do |
| --- | --- |
| **Off** | PCV is waiting for a scene. Choose your cast and click **Arm scene**. |
| **Armed**, followed by deafening silence | Choose a speaker and listener, enter a direction and start the exchange. In Solo, click **Reflect aloud**. |
| **Nobody nearby**, especially after travelling | Keep Skyrim in focus and unpaused, move close to the NPCs and click **Refresh**. Check that CHIM knows them. PCV won’t register a stranger just because you stood next to them in a pub. |
| A selected NPC disappears when you arm | PCV rechecks the cast. Refresh and select the people still present. |
| Skyrim didn’t take the turn | Return to Skyrim, unpause it and check the connection. Try the in-game panel if switching to a browser pauses your game. |
| **CHIM completed · playback unconfirmed** | CHIM finished processing the turn. It can’t guarantee the audio reached your speakers. If you heard it, carry on. |
| **not_played** or **continuation_failed** | Check the last line you actually heard. A reported playback failure excludes that turn from PCV’s working transcript. Once the game is responsive, continue from the last successful beat. |
| A reply stays **queued** | In Pair, Group and Free, PCV allows five minutes per turn. CHIM can still report a failure sooner. Click **Refresh** to check progress. Sending the same direction twice may get you an encore. |
| **expired (timeout)** | Automatic replies stop. Keep the scene open and click **Refresh**. If CHIM sends the missing reply while the turn is still in the recent list, PCV can fill the gap without restarting the exchange. Continue with a new direction when you’re ready. |

## Under the hood

On **Open**, **Refresh** and **Arm scene**, PCV asks the game who’s near the player via `bgl.nearby.get`. It checks up to 20 candidates, nearest first. Only loaded, living NPCs that CHIM can identify by their game reference make the list. Two guards can share a name. They should probably keep separate diaries.

A live scan that finds nobody wins. If the game can’t answer, PCV checks CHIM’s recent reports for this playthrough, up to 24 events and five **in-game** minutes back. Outdoors, CHIM sometimes has no location ID. Those sightings are estimates. If the latest report says you arrived somewhere unidentified, PCV skips the crowd from your last stop. Refresh with the game running if anyone looks out of place. Party membership alone doesn’t count.

For multi-NPC scenes PCV requests full CHIM turns, directs the listener and starts the next turn when CHIM reports a reply. It keeps up to 16 transcript entries and shows up to 10 recent turns. The distinction matters when an answer was generated but playback failed. Solo uses a background worker to generate one line and hand it to CHIM for speech.

CHIM can hide up to 128 action names per turn. Other plugins may still supply descriptive text or offer an action PCV didn’t see. A late playback failure can also arrive after the next reply is already queued.

**Why beta?** In a live Pair test on an earlier build, the NPCs kept the conversation private for six turns. One reply took 154 seconds. I’d given it 150, so the plugin stopped the exchange and lost the line. I have since been advised that interrupting people is rude. This build passed an offline replay of that delay. It still needs an in-game check.

[Report a problem](https://github.com/Francisco-boop-001/CHIM4-PrivateConversation/issues) with your PCV and CHIM versions, scene mode, in-game or browser panel, the exact status and the last line you actually heard. Please redact private dialogue. The llama has enough material.
