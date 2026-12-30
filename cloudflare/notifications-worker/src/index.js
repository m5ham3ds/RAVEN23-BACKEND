const UUID_PATTERN = /^[0-9a-f]{8}-[0-9a-f]{4}-[1-8][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i;

function hex(bytes) {
  return Array.from(new Uint8Array(bytes), (value) => value.toString(16).padStart(2, "0")).join("");
}

async function signDelivery(secret, timestamp, body) {
  const encoder = new TextEncoder();
  const key = await crypto.subtle.importKey(
    "raw",
    encoder.encode(secret),
    { name: "HMAC", hash: "SHA-256" },
    false,
    ["sign"],
  );
  const signature = await crypto.subtle.sign("HMAC", key, encoder.encode(`${timestamp}.${body}`));
  return hex(signature);
}

function retryDelay(attempts) {
  const attempt = Math.max(1, Number.isInteger(attempts) ? attempts : 1);
  return Math.min(300, 10 * (2 ** Math.min(attempt - 1, 4)));
}

async function processMessage(message, env) {
  const outboxId = message?.body?.outbox_id;
  if (typeof outboxId !== "string" || ! UUID_PATTERN.test(outboxId)) {
    message.ack();
    return;
  }

  if (!env.BACKEND_DELIVERY_URL || !env.DELIVERY_SECRET || env.DELIVERY_SECRET.length < 32) {
    message.retry({ delaySeconds: 300 });
    return;
  }

  const timestamp = Math.floor(Date.now() / 1000).toString();
  const body = JSON.stringify({ outbox_id: outboxId });
  const signature = await signDelivery(env.DELIVERY_SECRET, timestamp, body);

  try {
    const response = await fetch(env.BACKEND_DELIVERY_URL, {
      method: "POST",
      headers: {
        "content-type": "application/json",
        "accept": "application/json",
        "x-raven23-timestamp": timestamp,
        "x-raven23-signature": signature,
      },
      body,
    });

    if (!response.ok) {
      message.retry({ delaySeconds: retryDelay(message.attempts) });
      return;
    }

    const result = await response.json().catch(() => null);
    if (result?.status === "retry") {
      const requestedDelay = Number(result.retry_after_seconds);
      message.retry({
        delaySeconds: Number.isFinite(requestedDelay)
          ? Math.max(1, Math.min(300, Math.floor(requestedDelay)))
          : retryDelay(message.attempts),
      });
      return;
    }

    if (["delivered", "duplicate", "skipped", "failed"].includes(result?.status)) {
      message.ack();
      return;
    }

    message.retry({ delaySeconds: retryDelay(message.attempts) });
  } catch {
    message.retry({ delaySeconds: retryDelay(message.attempts) });
  }
}

export default {
  async fetch(request) {
    const url = new URL(request.url);
    if (request.method === "GET" && url.pathname === "/health") {
      return Response.json({ success: true, service: "raven23-notifications-worker" });
    }

    return Response.json({ success: false, message: "Not found." }, { status: 404 });
  },

  async queue(batch, env) {
    await Promise.all(batch.messages.map((message) => processMessage(message, env)));
  },
};

export { processMessage, retryDelay, signDelivery };
