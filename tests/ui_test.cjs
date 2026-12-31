"use strict";

const test = require("node:test");
const assert = require("node:assert/strict");
const app = require("../CHIM/Plugins/private-conversation/ingame/app.js");

function makeElement(tag, id) {
  const listeners = new Map();
  const children = [];
  return {
    tagName: tag.toUpperCase(),
    id: id || "",
    value: "",
    checked: false,
    disabled: false,
    hidden: false,
    textContent: "",
    className: "",
    children,
    set innerHTML(val) {
      if (val === "") children.length = 0;
    },
    get innerHTML() {
      return children.map((c) => c.textContent).join("");
    },
    appendChild(child) {
      children.push(child);
      return child;
    },
    addEventListener(type, fn) {
      if (!listeners.has(type)) listeners.set(type, []);
      listeners.get(type).push(fn);
    },
    async dispatch(type) {
      for (const fn of listeners.get(type) || []) {
        await fn({ target: this });
      }
    }
  };
}

function makeDoc() {
  const ids = [
    "window-nav", "back-button", "close-button", "status-dot", "phase",
    "scene-summary", "refresh-button", "notice", "spectator-banner", "cast-meta",
    "scene-mode", "bystanders", "turn-length", "max-turns-field", "max-turns",
    "include-player", "allow-actions-field", "allow-actions", "cast-count",
    "actor-options", "scene-card", "arm-button", "pause-button", "resume-button",
    "end-button", "direct-panel", "live-progress", "routing-row", "speaker",
    "listener", "input-label", "turn-text", "send-button", "input-help",
    "solo-status", "recent-turns", "setup-panel", "edit-setup-button",
    "setup-note", "scene-workspace", "input-count"
  ];
  const elements = new Map();
  for (const id of ids) elements.set(id, makeElement("div", id));
  elements.get("scene-mode").value = "pair";
  elements.get("bystanders").value = "exclude";
  elements.get("turn-length").value = "normal";
  elements.get("max-turns").value = "4";
  return {
    elements,
    getElementById(id) { return elements.get(id) || null; },
    createElement(tag) { return makeElement(tag, ""); }
  };
}

test("loads cast/status via bridge, arms Pair, sends turn, pauses, and ends", async () => {
  const doc = makeDoc();
  const calls = [];
  let currentStatus = {
    ok: true,
    playthroughActive: true,
    spectatorEnabled: true,
    phase: "off",
    scene: null,
    activeTurn: null,
    pendingSolo: null,
    recentTurns: []
  };

  const bridge = {
    async callRoute(method, path, options) {
      calls.push({ method, path, body: options ? options.body : undefined });
      if (method === "GET" && path === "cast") {
        return { httpStatus: 200, body: { ok: true, actors: [{ characterId: 12, name: "Mira" }, { characterId: 13, name: "Nils" }] } };
      }
      if (method === "GET" && path === "status") {
        return { httpStatus: 200, body: currentStatus };
      }
      if (method === "POST" && path === "arm") {
        currentStatus = {
          ...currentStatus,
          phase: "armed",
          scene: { id: "s1", mode: "pair", actors: [{ characterId: 12, name: "Mira" }, { characterId: 13, name: "Nils" }], includePlayer: false, maxTurns: 4 }
        };
        return { httpStatus: 200, body: currentStatus };
      }
      if (method === "POST" && path === "send") {
        currentStatus = {
          ...currentStatus,
          activeTurn: { turnId: "t1", speakerName: "Mira", listenerName: "Nils", turnNumber: 1, maxTurns: 4 }
        };
        return { httpStatus: 200, body: currentStatus };
      }
      if (method === "POST" && path === "pause") {
        currentStatus = { ...currentStatus, phase: "paused", activeTurn: null };
        return { httpStatus: 200, body: currentStatus };
      }
      if (method === "POST" && path === "end") {
        currentStatus = { ...currentStatus, phase: "off", scene: null, activeTurn: null };
        return { httpStatus: 200, body: currentStatus };
      }
      return { httpStatus: 404, body: { ok: false } };
    }
  };

  const ui = app.init(doc, { bridge, setTimeout: () => 1, clearTimeout: () => {} });
  await ui.ready;

  // Spectator warning shown for Pair when spectatorEnabled=true.
  assert.equal(doc.getElementById("spectator-banner").hidden, false);
  assert.equal(doc.getElementById("arm-button").disabled, true);

  // Select Mira and Nils.
  const chips = doc.getElementById("actor-options").children;
  assert.equal(chips.length, 2);
  chips[0].children[0].checked = true;
  await chips[0].children[0].dispatch("change");
  chips[1].children[0].checked = true;
  await chips[1].children[0].dispatch("change");
  assert.equal(doc.getElementById("arm-button").disabled, false);

  await doc.getElementById("arm-button").dispatch("click");
  assert.equal(doc.getElementById("phase").textContent, "Armed");
  assert.equal(doc.getElementById("direct-panel").hidden, false);
  assert.equal(doc.getElementById("setup-panel").hidden, true);
  assert.equal(doc.getElementById("edit-setup-button").hidden, false);
  assert.equal(doc.getElementById("edit-setup-button").textContent, "New setup");
  assert.equal(doc.getElementById("arm-button").textContent, "Replace scene");
  await doc.getElementById("edit-setup-button").dispatch("click");
  assert.equal(doc.getElementById("setup-panel").hidden, false);
  assert.equal(doc.getElementById("setup-note").textContent, "Arming these settings replaces the current scene.");

  doc.getElementById("turn-text").value = "Ask about the gate.";
  await doc.getElementById("send-button").dispatch("click");
  const sendCall = calls.find((c) => c.method === "POST" && c.path === "send");
  assert.equal(sendCall.body.text, "Ask about the gate.");
  assert.equal(sendCall.body.speakerCharacterId, 12);
  assert.equal(sendCall.body.listenerCharacterId, 13);
  assert.equal(typeof sendCall.body.requestId, "string");
  assert.ok(sendCall.body.requestId.length > 0);

  await doc.getElementById("pause-button").dispatch("click");
  assert.equal(doc.getElementById("phase").textContent, "Paused");

  await doc.getElementById("end-button").dispatch("click");
  assert.equal(doc.getElementById("phase").textContent, "Off");
});

test("Solo mode disables includePlayer, hides maxTurns/actions, and hides window nav in web mode", async () => {
  const doc = makeDoc();
  const fetchCalls = [];
  const fakeFetch = async (url, init) => {
    fetchCalls.push({ url, method: init.method });
    return {
      status: 200,
      async json() {
        if (url.endsWith("/cast")) return { ok: true, actors: [{ characterId: 10, name: "Lydia" }] };
        return { ok: true, phase: "off", scene: null, activeTurn: null, pendingSolo: null, recentTurns: [], spectatorEnabled: true };
      }
    };
  };

  const ui = app.init(doc, { bridge: null, fetch: fakeFetch, apiBase: "/api/v1/plugin/private-conversation", setTimeout: () => 1, clearTimeout: () => {} });
  await ui.ready;

  assert.equal(doc.getElementById("window-nav").hidden, true);
  assert.equal(fetchCalls.length, 2);

  doc.getElementById("include-player").checked = true;
  doc.getElementById("scene-mode").value = "solo";
  await doc.getElementById("scene-mode").dispatch("change");

  assert.equal(doc.getElementById("include-player").disabled, true);
  assert.equal(doc.getElementById("include-player").checked, false);
  assert.equal(doc.getElementById("max-turns-field").hidden, true);
  assert.equal(doc.getElementById("allow-actions-field").hidden, true);
  assert.equal(doc.getElementById("spectator-banner").hidden, true);
});

test("bridge failures preserve a helpful 409 body and hide transport status zero", async () => {
  const failure = { ok: false, error: "stale_scope", message: "The scene changed. Refresh before continuing." };
  const client = app.createApiClient({
    async callRoute() {
      return { httpStatus: 409, routeStatus: 409, body: failure };
    }
  });
  assert.deepEqual(await client("POST", "arm", {}), failure);

  const disconnected = app.createApiClient({
    async callRoute() {
      return { httpStatus: 0, routeStatus: 0, body: null };
    }
  });
  const answer = await disconnected("GET", "status");
  assert.match(answer.message, /Could not reach the CHIM server/);
  assert.doesNotMatch(answer.message, /HTTP 0/);
});

test("empty or failed cast refresh clears stale selections and prevents arming", async () => {
  const doc = makeDoc();
  let castResponse = { httpStatus: 200, body: { ok: true, actors: [] } };
  let castCalls = 0;
  const nonReadCalls = [];
  const bridge = {
    async callRoute(method, path) {
      if (method === "GET" && path === "cast") {
        castCalls += 1;
        return castResponse;
      }
      if (method === "GET" && path === "status") return { httpStatus: 200, body: { ok: true, phase: "off", scene: null, activeTurn: null, pendingSolo: null, recentTurns: [] } };
      nonReadCalls.push({ method, path });
      return { httpStatus: 404, body: { ok: false, message: "Unexpected route." } };
    }
  };
  const ui = app.init(doc, { bridge, setTimeout: () => 1, clearTimeout: () => {} });
  await ui.ready;
  assert.equal(castCalls, 1);
  assert.match(doc.getElementById("actor-options").children[0].textContent, /No nearby CHIM NPCs found/);
  assert.match(doc.getElementById("actor-options").children[0].textContent, /Move closer.*Refresh/);
  assert.doesNotMatch(doc.getElementById("actor-options").children[0].textContent, /speak/i);
  assert.equal(doc.getElementById("refresh-button").disabled, false);

  castResponse = { httpStatus: 200, body: { ok: true, actors: [{ characterId: 12, name: "Mira", role: "present" }, { characterId: 13, name: "Nils", role: "present" }] } };
  await doc.getElementById("refresh-button").dispatch("click");
  assert.equal(castCalls, 2);
  assert.equal(doc.getElementById("actor-options").children.length, 2);
  assert.equal(doc.getElementById("actor-options").children[0].children[1].textContent, "Mira");

  const chips = doc.getElementById("actor-options").children;
  chips[0].children[0].checked = true;
  await chips[0].children[0].dispatch("change");
  chips[1].children[0].checked = true;
  await chips[1].children[0].dispatch("change");
  assert.equal(doc.getElementById("arm-button").disabled, false);

  castResponse = { httpStatus: 503, routeStatus: 503, body: { ok: false, error: "cast_unavailable", message: "Nearby cast is unavailable; refresh status." } };
  await doc.getElementById("refresh-button").dispatch("click");
  assert.equal(doc.getElementById("actor-options").children.length, 1);
  assert.equal(doc.getElementById("arm-button").disabled, true);
  assert.equal(doc.getElementById("cast-meta").textContent, "Unavailable");
  assert.equal(doc.getElementById("notice").textContent, "Nearby cast is unavailable; refresh status.");
  assert.match(doc.getElementById("actor-options").children[0].textContent, /scan is unavailable/i);
  assert.equal(doc.getElementById("refresh-button").disabled, false);

  castResponse = { httpStatus: 200, body: { ok: true } };
  await doc.getElementById("refresh-button").dispatch("click");
  assert.equal(doc.getElementById("cast-meta").textContent, "Unavailable");
  assert.equal(doc.getElementById("notice").textContent, "Nearby NPC scan returned an invalid response.");

  castResponse = { httpStatus: 200, body: { ok: true, actors: [{ characterId: 12, name: "Mira" }, { characterId: 13, name: "Nils" }] } };
  await doc.getElementById("refresh-button").dispatch("click");
  for (const chip of doc.getElementById("actor-options").children) {
    chip.children[0].checked = true;
    await chip.children[0].dispatch("change");
  }
  assert.equal(doc.getElementById("arm-button").disabled, false);
  castResponse = { httpStatus: 200, body: { ok: true, actors: [] } };
  await doc.getElementById("refresh-button").dispatch("click");
  assert.equal(doc.getElementById("actor-options").children.length, 1);
  assert.equal(doc.getElementById("arm-button").disabled, true);
  assert.equal(doc.getElementById("cast-meta").textContent, "0 nearby");
  assert.deepEqual(nonReadCalls, []);
});

test("newer Refresh wins over a slower initial cast scan", async () => {
  const doc = makeDoc();
  let resolveInitialCast;
  const initialCast = new Promise((resolve) => { resolveInitialCast = resolve; });
  let castCalls = 0;
  const bridge = {
    async callRoute(method, path) {
      if (method === "GET" && path === "cast") {
        castCalls += 1;
        if (castCalls === 1) return initialCast;
        return { httpStatus: 200, body: { ok: true, actors: [] } };
      }
      if (method === "GET" && path === "status") {
        return { httpStatus: 200, body: { ok: true, phase: "off", scene: null, activeTurn: null, pendingSolo: null, recentTurns: [] } };
      }
      return { httpStatus: 404, body: { ok: false, message: "Unexpected route." } };
    }
  };
  const ui = app.init(doc, { bridge, setTimeout: () => 1, clearTimeout: () => {} });
  assert.equal(castCalls, 1);

  await doc.getElementById("refresh-button").dispatch("click");
  assert.equal(castCalls, 2);
  assert.equal(doc.getElementById("cast-meta").textContent, "0 nearby");

  resolveInitialCast({ httpStatus: 200, body: { ok: true, actors: [{ characterId: 99, name: "Old scan", role: "present" }] } });
  await ui.ready;
  assert.equal(doc.getElementById("cast-meta").textContent, "0 nearby");
  assert.match(doc.getElementById("actor-options").children[0].textContent, /No nearby CHIM NPCs found/);
  assert.equal(doc.getElementById("refresh-button").disabled, false);
});

test("direction and player line limits are visible, codepoint based, and never truncated", async () => {
  async function startScene(includePlayer) {
    const doc = makeDoc();
    let currentStatus = { ok: true, phase: "off", scene: null, activeTurn: null, pendingSolo: null, recentTurns: [], spectatorEnabled: false };
    const sent = [];
    const bridge = {
      async callRoute(method, path, options) {
        if (method === "GET" && path === "cast") {
          return { httpStatus: 200, body: { ok: true, actors: [{ characterId: 12, name: "Mira" }, { characterId: 13, name: "Nils" }] } };
        }
        if (method === "GET" && path === "status") return { httpStatus: 200, body: currentStatus };
        if (method === "POST" && path === "arm") {
          currentStatus = { ...currentStatus, phase: "armed", scene: { id: "s1", mode: "pair", actors: [{ characterId: 12, name: "Mira" }, { characterId: 13, name: "Nils" }], includePlayer, maxTurns: 1 } };
          return { httpStatus: 200, body: currentStatus };
        }
        if (method === "POST" && path === "send") {
          sent.push(options.body);
          return { httpStatus: 200, body: currentStatus };
        }
        return { httpStatus: 404, body: { ok: false, message: "Unexpected route." } };
      }
    };
    const ui = app.init(doc, { bridge, setTimeout: () => 1, clearTimeout: () => {} });
    await ui.ready;
    const chips = doc.getElementById("actor-options").children;
    for (const chip of chips) {
      chip.children[0].checked = true;
      await chip.children[0].dispatch("change");
    }
    doc.getElementById("include-player").checked = includePlayer;
    await doc.getElementById("arm-button").dispatch("click");
    return { doc, sent };
  }

  for (const scenario of [{ includePlayer: true, limit: 1000 }, { includePlayer: false, limit: 2000 }]) {
    const { doc, sent } = await startScene(scenario.includePlayer);
    const input = doc.getElementById("turn-text");
    input.value = "🌟".repeat(scenario.limit + 1);
    await input.dispatch("input");
    assert.equal(doc.getElementById("input-count").textContent, (scenario.limit + 1) + " / " + scenario.limit + " characters");
    assert.equal(doc.getElementById("send-button").disabled, true);
    await doc.getElementById("send-button").dispatch("click");
    assert.equal(sent.length, 0);
    assert.equal(input.value, "🌟".repeat(scenario.limit + 1));
    assert.match(doc.getElementById("notice").textContent, /shorten it to send/);

    input.value = "🌟".repeat(scenario.limit);
    await input.dispatch("input");
    assert.equal(doc.getElementById("send-button").disabled, false);
    await doc.getElementById("send-button").dispatch("click");
    assert.equal(sent.length, 1);
    assert.equal(Array.from(sent[0].text).length, scenario.limit);
  }
});

test("recent lines remain readable and playback failures show actionable, honest guidance", async () => {
  const doc = makeDoc();
  const bridge = {
    async callRoute(method, path) {
      if (method === "GET" && path === "cast") return { httpStatus: 200, body: { ok: true, actors: [] } };
      if (method === "GET" && path === "status") return { httpStatus: 200, body: {
        ok: true,
        phase: "off",
        scene: null,
        activeTurn: null,
        pendingSolo: null,
        recentTurns: [
          { turnId: "turn-51", mode: "pair", speaker: "Mira", listener: "Nils", line: "The bridge is clear.", status: "failed", reason: "not_played" },
          { turnId: "turn-52", mode: "pair", speaker: "Nils", listener: "Mira", line: "I can still see the tower.", status: "failed", reason: "continuation_failed" },
          { turnId: "turn-53", mode: "pair", speaker: "Mira", listener: "Nils", line: "The room quieted.", status: "spoken" }
        ]
      } };
      return { httpStatus: 404, body: { ok: false } };
    }
  };
  const ui = app.init(doc, { bridge, setTimeout: () => 1, clearTimeout: () => {} });
  await ui.ready;
  const turns = doc.getElementById("recent-turns").children;
  assert.equal(turns.length, 3);
  assert.equal(turns[0].children[0].children[1].textContent, "CHIM completed · playback unconfirmed");
  assert.match(turns[0].children[1].textContent, /The room quieted/);
  assert.match(turns[1].children[1].textContent, /I can still see the tower/);
  assert.match(turns[1].children[2].textContent, /Check the game connection/);
  assert.match(turns[2].children[1].textContent, /The bridge is clear/);
  assert.match(turns[2].children[2].textContent, /Saved text or audio is not confirmed/);
  assert.match(turns[2].children[2].textContent, /No automatic retry was sent/);
});

test("queued reply gets bounded read-only follow-ups until a late playback outcome", async () => {
  const doc = makeDoc();
  const timers = [];
  const calls = [];
  let statusReads = 0;
  const scene = { id: "s1", mode: "pair", actors: [{ characterId: 12, name: "Mira" }, { characterId: 13, name: "Nils" }], includePlayer: false, maxTurns: 4 };
  const bridge = {
    async callRoute(method, path) {
      calls.push({ method, path });
      if (method === "GET" && path === "cast") return { httpStatus: 200, body: { ok: true, actors: scene.actors } };
      if (method === "GET" && path === "status") {
        statusReads += 1;
        const settled = statusReads === 7;
        return { httpStatus: 200, body: {
          ok: true,
          phase: "armed",
          scene,
          activeTurn: null,
          pendingSolo: null,
          recentTurns: [
            { turnId: "turn-41", mode: "pair", speaker: "Mira", listener: "Nils", line: "The bridge is clear.", status: settled ? "failed" : "queued", reason: settled ? "not_played" : null },
            { turnId: "turn-42", mode: "pair", speaker: "Nils", listener: "Mira", line: "I heard the warning.", status: "failed", reason: "continuation_failed" }
          ]
        } };
      }
      return { httpStatus: 404, body: { ok: false } };
    }
  };
  const ui = app.init(doc, {
    bridge,
    setTimeout(fn, delay) {
      assert.equal(delay, 2000);
      timers.push(fn);
      return timers.length;
    },
    clearTimeout() {}
  });
  await ui.ready;
  assert.equal(statusReads, 1);
  assert.equal(timers.length, 1);
  for (let i = 0; i < 6; i += 1) {
    const followup = timers.shift();
    assert.equal(typeof followup, "function");
    await followup();
  }
  assert.equal(statusReads, 7);
  assert.equal(timers.length, 0);
  assert.equal(calls.filter((call) => call.method === "POST").length, 0);
  const turns = doc.getElementById("recent-turns").children;
  const warning = turns[1].children[2].textContent;
  assert.match(warning, /excluded from the PCV transcript/);
  assert.match(warning, /No automatic retry was sent/);
});

test("a newer queued turn gets its own follow-up budget", async () => {
  const doc = makeDoc();
  const timers = [];
  let statusReads = 0;
  const scene = { id: "s1", mode: "pair", actors: [{ characterId: 12, name: "Mira" }, { characterId: 13, name: "Nils" }], includePlayer: false, maxTurns: 4 };
  const bridge = {
    async callRoute(method, path) {
      if (method === "GET" && path === "cast") return { httpStatus: 200, body: { ok: true, actors: scene.actors } };
      if (method === "GET" && path === "status") {
        statusReads += 1;
        const recentTurns = [
          { turnId: "turn-old", mode: "pair", speaker: "Mira", listener: "Nils", line: "The old reply.", status: "queued" },
          { turnId: "turn-failed", mode: "pair", speaker: "Nils", listener: "Mira", line: "The next turn failed.", status: "failed", reason: "continuation_failed" }
        ];
        if (statusReads >= 8) {
          recentTurns.push({ turnId: "turn-new", mode: "pair", speaker: "Mira", listener: "Nils", line: "A fresh reply.", status: "queued" });
        }
        return { httpStatus: 200, body: { ok: true, phase: "armed", scene, activeTurn: null, pendingSolo: null, recentTurns } };
      }
      return { httpStatus: 404, body: { ok: false } };
    }
  };
  const ui = app.init(doc, { bridge, setTimeout: (fn) => { timers.push(fn); return timers.length; }, clearTimeout() {} });
  await ui.ready;
  for (let i = 0; i < 6; i += 1) {
    const followup = timers.shift();
    assert.equal(typeof followup, "function");
    await followup();
  }
  assert.equal(statusReads, 7);
  assert.equal(timers.length, 0);
  const turns = doc.getElementById("recent-turns").children;
  assert.match(turns[1].children[2].textContent, /Use Refresh to check this turn again/);

  await ui.refreshStatus();
  assert.equal(statusReads, 8);
  assert.equal(timers.length, 1);
});

test("queued Solo reply does not add follow-up status reads", async () => {
  const doc = makeDoc();
  const timers = [];
  const bridge = {
    async callRoute(method, path) {
      if (method === "GET" && path === "cast") return { httpStatus: 200, body: { ok: true, actors: [] } };
      if (method === "GET" && path === "status") return { httpStatus: 200, body: {
        ok: true,
        phase: "armed",
        scene: { id: "s1", mode: "solo", actors: [{ characterId: 12, name: "Mira" }], includePlayer: false, maxTurns: 1 },
        activeTurn: null,
        pendingSolo: null,
        recentTurns: [{ turnId: "solo-1", mode: "solo", speaker: "Mira", listener: "Self", line: "I will remember this.", status: "queued" }]
      } };
      return { httpStatus: 404, body: { ok: false } };
    }
  };
  const ui = app.init(doc, { bridge, setTimeout: (fn) => { timers.push(fn); return timers.length; }, clearTimeout() {} });
  await ui.ready;
  assert.equal(timers.length, 0);
});

test("rejected bridge and fetch calls return transport errors and clear stale cast", async () => {
  const bridgeClient = app.createApiClient({ async callRoute() { throw new Error("disconnected"); } });
  const bridgeFailure = await bridgeClient("GET", "cast");
  assert.equal(bridgeFailure.ok, false);
  assert.match(bridgeFailure.message, /CHIM request failed/);

  const fetchClient = app.createApiClient(null, async () => { throw new Error("offline"); }, "/api");
  const fetchFailure = await fetchClient("GET", "cast");
  assert.equal(fetchFailure.ok, false);
  assert.match(fetchFailure.message, /Check the connection and refresh/);

  const doc = makeDoc();
  let failCast = false;
  const bridge = {
    async callRoute(method, path) {
      if (method === "GET" && path === "cast") {
        if (failCast) throw new Error("disconnected");
        return { httpStatus: 200, body: { ok: true, actors: [{ characterId: 12, name: "Mira" }, { characterId: 13, name: "Nils" }] } };
      }
      if (method === "GET" && path === "status") return { httpStatus: 200, body: { ok: true, phase: "off", scene: null, activeTurn: null, pendingSolo: null, recentTurns: [] } };
      return { httpStatus: 404, body: { ok: false } };
    }
  };
  const ui = app.init(doc, { bridge, setTimeout: () => 1, clearTimeout: () => {} });
  await ui.ready;
  for (const chip of doc.getElementById("actor-options").children) {
    chip.children[0].checked = true;
    await chip.children[0].dispatch("change");
  }
  assert.equal(doc.getElementById("arm-button").disabled, false);
  failCast = true;
  await doc.getElementById("refresh-button").dispatch("click");
  assert.equal(doc.getElementById("actor-options").children.length, 1);
  assert.equal(doc.getElementById("arm-button").disabled, true);
  assert.match(doc.getElementById("notice").textContent, /CHIM request failed/);
});
