import assert from "node:assert/strict";
import { test } from "node:test";
import { observeBoot } from "../../src/shell/boot-events.js";

const origin = "https://school.example:8443";

function setup() {
  const messages = [];
  const host = new EventTarget();
  host.parent = { postMessage: (...args) => messages.push(args) };
  const boot = observeBoot(host);
  function send(overrides = {}) {
    host.dispatchEvent(
      Object.assign(new Event("message"), {
        source: host.parent,
        origin,
        data: { type: "moodle-playground:enable", version: 1 },
        ...overrides,
      }),
    );
  }
  return { boot, host, send, messages };
}

test("standalone and invalid deployment origins stay silent", () => {
  const top = {};
  top.parent = top;
  assert.equal(observeBoot(top), null);
  for (const value of [
    undefined,
    "*",
    "null",
    "http://school.example",
    "https://",
    `${origin}/`,
    `${origin}/path`,
  ]) {
    const { boot, send, messages } = setup();
    send();
    boot.configure(value);
    boot.signal("error");
    assert.deepEqual(messages, []);
  }
});

test("only the configured parent can enable the exact v1 contract", () => {
  const { boot, send, messages } = setup();
  boot.configure(origin);
  send({ source: {} });
  send({ origin: "null" });
  send({ origin: "https://school.example" });
  send({ data: { type: "moodle-playground:enable", version: 2 } });
  send({ data: { type: "moodle-playground:enable", version: 1, extra: true } });
  boot.signal("error");
  assert.deepEqual(messages, []);
});

test("early consent survives async config and either readiness order", () => {
  for (const first of ["ready", "frame-ready"]) {
    const { boot, send, messages } = setup();
    send();
    boot.configure(origin);
    boot.signal("progress");
    boot.signal(first);
    boot.signal(first);
    assert.deepEqual(messages, []);
    boot.signal(first === "ready" ? "frame-ready" : "ready");
    boot.signal("error");
    assert.deepEqual(messages, [
      [
        { type: "moodle-playground:boot", version: 1, outcome: "completed" },
        origin,
      ],
    ]);
  }
});

test("early failure closes the attempt, without replay", () => {
  const { boot, send, messages } = setup();
  boot.configure(origin);
  send();
  boot.signal("error");
  boot.signal("ready");
  boot.signal("frame-ready");
  assert.deepEqual(messages, [
    [{ type: "moodle-playground:boot", version: 1, outcome: "failed" }, origin],
  ]);
});

test("leaving the page closes the attempt", () => {
  const { boot, host, send, messages } = setup();
  boot.configure(origin);
  send();
  host.dispatchEvent(new Event("beforeunload"));
  // Firefox and WebKit then reject the requests in flight.
  boot.signal("error");
  assert.deepEqual(messages, []);
});

test("browsers without URL.canParse still report", (t) => {
  const { canParse } = URL;
  t.after(() => {
    URL.canParse = canParse;
  });
  delete URL.canParse;
  const { boot, send, messages } = setup();
  boot.configure(origin);
  send();
  boot.signal("error");
  assert.equal(messages.length, 1);
});
