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


async function runScheduledTasks(env) {
  if (!env.BACKEND_SCHEDULER_URL || !env.DELIVERY_SECRET || env.DELIVERY_SECRET.length < 32) {
    console.error("RAVEN23 scheduled backend callback is not configured.");
    return false;
  }

  const timestamp = Math.floor(Date.now() / 1000).toString();
  const body = "{}";
  const signature = await signDelivery(env.DELIVERY_SECRET, timestamp, body);
  const requestOptions = {
    method: "POST",
    headers: {
      "content-type": "application/json",
      "accept": "application/json",
      "x-raven23-timestamp": timestamp,
      "x-raven23-signature": signature,
    },
    body,
  };
  const retryDelays = [20000, 30000, 45000];

  for (let attempt = 0; attempt <= retryDelays.length; attempt++) {
    try {
      const response = await fetch(env.BACKEND_SCHEDULER_URL, {
        ...requestOptions,
        signal: AbortSignal.timeout(60000),
      });

      const contentType = (response.headers.get("content-type") || "").toLowerCase();
      if (!response.ok || !contentType.includes("application/json")) {
        const mayBeColdStart = !contentType.includes("application/json")
          || [502, 503, 504].includes(response.status);

        if (mayBeColdStart && attempt < retryDelays.length) {
          await new Promise((resolve) => setTimeout(resolve, retryDelays[attempt]));
          continue;
        }

        console.error("RAVEN23 scheduled backend callback was rejected.", { status: response.status });
        return false;
      }

      const result = await response.json().catch(() => null);
      if (result?.success === true && ["completed", "already_running"].includes(result.status)) {
        console.log("RAVEN23 scheduled backend run acknowledged.", { status: result.status });
        return true;
      }

      console.error("RAVEN23 scheduled backend returned an unexpected result.");
      return false;
    } catch {
      if (attempt < retryDelays.length) {
        await new Promise((resolve) => setTimeout(resolve, retryDelays[attempt]));
        continue;
      }

      console.error("RAVEN23 scheduled backend callback failed after wake retries.");
      return false;
    }
  }

  return false;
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
    const messages = Array.isArray(batch?.messages) ? batch.messages : [];
    if (messages.length === 0) {
      return;
    }

    console.log("RAVEN23 notification queue batch received.", {
      message_count: messages.length,
    });
    await Promise.all(messages.map((message) => processMessage(message, env)));
  },

  async scheduled(controller, env) {
    await runScheduledTasks(env);
  },
};

export { processMessage, retryDelay, signDelivery, runScheduledTasks };
