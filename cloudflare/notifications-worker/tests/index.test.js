import test from "node:test";
import assert from "node:assert/strict";
import worker, { processMessage, retryDelay, signDelivery } from "../src/index.js";

function fakeMessage(body, attempts = 1) {
  return {
    body,
    attempts,
    acknowledged: false,
    retries: [],
    ack() { this.acknowledged = true; },
    retry(options) { this.retries.push(options); },
  };
}

test("health endpoint responds without exposing secrets", async () => {
  const response = await worker.fetch(new Request("https://worker.example/health"));
  assert.equal(response.status, 200);
  assert.deepEqual(await response.json(), { success: true, service: "raven23-notifications-worker" });
});

test("unknown HTTP routes are not an enqueue or delivery surface", async () => {
  const response = await worker.fetch(new Request("https://worker.example/internal/enqueue", { method: "POST" }));
  assert.equal(response.status, 404);
});

test("invalid queue messages are acknowledged without backend requests", async () => {
  const message = fakeMessage({ outbox_id: "not-a-uuid" });
  await processMessage(message, { BACKEND_DELIVERY_URL: "https://api.example/deliver", DELIVERY_SECRET: "x".repeat(40) });
  assert.equal(message.acknowledged, true);
  assert.equal(message.retries.length, 0);
});

test("missing secrets retry rather than acknowledging a valid notification", async () => {
  const message = fakeMessage({ outbox_id: "8f3a6ad1-1f03-4ad1-8d82-0b4b8fdb7a22" });
  await processMessage(message, {});
  assert.equal(message.acknowledged, false);
  assert.deepEqual(message.retries, [{ delaySeconds: 300 }]);
});

test("delivery forwards only the outbox ID and authenticates the exact body", async () => {
  const originalFetch = globalThis.fetch;
  let captured;
  globalThis.fetch = async (url, options) => {
    captured = { url, options };
    return Response.json({ success: true, status: "delivered" });
  };
  try {
    const message = fakeMessage({ outbox_id: "8f3a6ad1-1f03-4ad1-8d82-0b4b8fdb7a22" });
    const secret = "worker-test-shared-secret-32-characters";
    await processMessage(message, { BACKEND_DELIVERY_URL: "https://api.example/internal/deliver", DELIVERY_SECRET: secret });
    assert.equal(message.acknowledged, true);
    assert.equal(captured.url, "https://api.example/internal/deliver");
    assert.deepEqual(JSON.parse(captured.options.body), { outbox_id: "8f3a6ad1-1f03-4ad1-8d82-0b4b8fdb7a22" });
    assert.equal(captured.options.headers["x-raven23-signature"].length, 64);
    assert.equal(captured.options.headers["x-raven23-timestamp"].length, 10);
    const expected = await signDelivery(secret, captured.options.headers["x-raven23-timestamp"], captured.options.body);
    assert.equal(captured.options.headers["x-raven23-signature"], expected);
    assert.equal(captured.options.body.includes("fcm"), false);
  } finally {
    globalThis.fetch = originalFetch;
  }
});

test("backend retry response is honored with a bounded delay", async () => {
  const originalFetch = globalThis.fetch;
  globalThis.fetch = async () => Response.json({ success: true, status: "retry", retry_after_seconds: 45 });
  try {
    const message = fakeMessage({ outbox_id: "8f3a6ad1-1f03-4ad1-8d82-0b4b8fdb7a22" });
    await processMessage(message, { BACKEND_DELIVERY_URL: "https://api.example/deliver", DELIVERY_SECRET: "a".repeat(40) });
    assert.deepEqual(message.retries, [{ delaySeconds: 45 }]);
    assert.equal(message.acknowledged, false);
  } finally {
    globalThis.fetch = originalFetch;
  }
});

test("backend and network failures retry with bounded exponential backoff", async () => {
  const originalFetch = globalThis.fetch;
  try {
    globalThis.fetch = async () => new Response("unavailable", { status: 503 });
    const failedResponse = fakeMessage({ outbox_id: "8f3a6ad1-1f03-4ad1-8d82-0b4b8fdb7a22" }, 3);
    await processMessage(failedResponse, { BACKEND_DELIVERY_URL: "https://api.example/deliver", DELIVERY_SECRET: "a".repeat(40) });
    assert.deepEqual(failedResponse.retries, [{ delaySeconds: 40 }]);

    globalThis.fetch = async () => { throw new Error("synthetic network failure"); };
    const networkFailure = fakeMessage({ outbox_id: "8f3a6ad1-1f03-4ad1-8d82-0b4b8fdb7a22" }, 5);
    await processMessage(networkFailure, { BACKEND_DELIVERY_URL: "https://api.example/deliver", DELIVERY_SECRET: "a".repeat(40) });
    assert.deepEqual(networkFailure.retries, [{ delaySeconds: 160 }]);
  } finally {
    globalThis.fetch = originalFetch;
  }
});

test("retry delay is capped", () => {
  assert.equal(retryDelay(1), 10);
  assert.equal(retryDelay(3), 40);
  assert.equal(retryDelay(99), 160);
});
