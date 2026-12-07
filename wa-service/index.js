/**
 * Layanan WhatsApp memakai Baileys (WhatsApp Web multi-device).
 *
 * Alur:
 *   1. Jalankan `npm start`, lalu scan QR yang muncul dengan nomor pengirim.
 *   2. Laravel mengirim HTTP POST ke /send: { to, message, image_url? }.
 *   3. Layanan ini mengirim pesan (opsional dengan gambar) ke pelanggan.
 *
 * Variabel lingkungan:
 *   WA_PORT           (default 3001)
 *   WA_SERVICE_TOKEN  (opsional; jika diisi, wajib dikirim sebagai Bearer token)
 *   WA_AUTH_DIR       (default ./auth)
 */

const {
  default: makeWASocket,
  useMultiFileAuthState,
  DisconnectReason,
  fetchLatestBaileysVersion,
  fetchLatestWaWebVersion,
} = require("@whiskeysockets/baileys");

const express = require("express");
const qrcode = require("qrcode-terminal");
const pino = require("pino");
const NodeCache = require("node-cache");
const fs = require("fs/promises");

const PORT = Number(process.env.WA_PORT || 3001);
const TOKEN = process.env.WA_SERVICE_TOKEN || "";
const AUTH_DIR = process.env.WA_AUTH_DIR || "./auth";
const MAX_IMAGE_BYTES = 8 * 1024 * 1024;

const app = express();
app.use(express.json({ limit: "12mb" }));

const msgRetryCounterCache = new NodeCache();

let sock = null;
let isReady = false;
let isInitializing = false;
let initPromise = null;
let reconnectAttempts = 0;
let reconnectTimer = null;
let lastGoodVersion = null;

async function resolveWaVersion() {
  const fetchers = [
    ["WA Web", fetchLatestWaWebVersion],
    ["Baileys", fetchLatestBaileysVersion],
  ].filter(([, fetchVersion]) => typeof fetchVersion === "function");

  for (const [source, fetchVersion] of fetchers) {
    const result = await fetchVersion();
    console.log(
      `ℹ️  Versi WA dari ${source}: ${result.version?.join(".")} (isLatest: ${result.isLatest})`
    );

    if (result.isLatest && result.version) {
      lastGoodVersion = result.version;
      return lastGoodVersion;
    }
  }

  if (lastGoodVersion) {
    console.log(`ℹ️  Memakai versi WA terakhir yang valid: ${lastGoodVersion.join(".")}`);
  } else {
    console.log("⚠️  Tidak dapat mengambil versi WA terbaru, memakai default Baileys.");
  }

  return lastGoodVersion;
}

async function startSock() {
  if (isInitializing) {
    return initPromise;
  }

  isInitializing = true;
  isReady = false;

  initPromise = (async () => {
    try {
      const { state, saveCreds } = await useMultiFileAuthState(AUTH_DIR);
      const version = await resolveWaVersion();

      sock = makeWASocket({
        ...(version ? { version } : {}),
        logger: pino({ level: "silent" }),
        auth: state,
        msgRetryCounterCache,
        printQRInTerminal: false,
        qrTimeout: 5 * 60 * 1000,
      });

      sock.ev.on("creds.update", saveCreds);

      sock.ev.on("connection.update", async (update) => {
        const { connection, lastDisconnect, qr } = update;

        if (qr) {
          console.log("📱 Scan QR berikut dengan WhatsApp nomor pengirim:");
          qrcode.generate(qr, { small: true });
        }

        if (connection === "open") {
          isReady = true;
          reconnectAttempts = 0;
          console.log("✅ WhatsApp siap digunakan.");
        }

        if (connection === "close") {
          isReady = false;
          sock = null;
          reconnectAttempts += 1;

          const statusCode = lastDisconnect?.error?.output?.statusCode;
          const needsNewQr = [
            DisconnectReason.loggedOut,
            DisconnectReason.badSession,
            DisconnectReason.forbidden,
            DisconnectReason.multideviceMismatch,
          ].includes(statusCode);

          console.log(
            `⚠️  Koneksi terputus (status ${statusCode ?? "unknown"}).`,
            statusCode === 405
              ? "Versi WA Web ditolak server, mencoba lagi dengan versi terbaru..."
              : needsNewQr
                ? "Sesi direset, QR baru akan muncul..."
                : "Menyambung ulang..."
          );

          if (reconnectTimer) {
            return;
          }

          const reconnectDelay = needsNewQr
            ? 1000
            : statusCode === 405
              ? 30000
              : Math.min(5000 * 2 ** (reconnectAttempts - 1), 60000);

          reconnectTimer = setTimeout(async () => {
            reconnectTimer = null;

            if (needsNewQr) {
              try {
                await fs.rm(AUTH_DIR, { recursive: true, force: true });
              } catch (err) {
                console.error("❌ Gagal menghapus sesi lama:", err.message);
              }

              reconnectAttempts = 0;
            }

            startSock();
          }, reconnectDelay);
        }
      });
    } catch (err) {
      console.error("❌ Gagal inisialisasi:", err.message);
      console.log("🔄 Coba lagi dalam 10 detik...");

      if (!reconnectTimer) {
        reconnectTimer = setTimeout(() => {
          reconnectTimer = null;
          startSock();
        }, 10000);
      }
    } finally {
      isInitializing = false;
      initPromise = null;
    }
  })();

  return initPromise;
}

async function sendWithRetry(fn, retries = 3, delay = 3000) {
  let lastError;

  for (let attempt = 1; attempt <= retries; attempt++) {
    try {
      return await fn();
    } catch (err) {
      lastError = err;
      console.log(`🔄 Percobaan ${attempt}/${retries} gagal: ${err.message}`);

      if (attempt < retries) {
        await new Promise((resolve) => setTimeout(resolve, delay));
      }
    }
  }

  throw lastError;
}

async function resolveImage(image, imageUrl) {
  if (image) {
    return Buffer.from(image, "base64");
  }

  if (!imageUrl) {
    return null;
  }

  const response = await fetch(imageUrl);

  if (!response.ok) {
    throw new Error(`Gagal mengambil gambar (HTTP ${response.status})`);
  }

  const buffer = Buffer.from(await response.arrayBuffer());

  if (buffer.length > MAX_IMAGE_BYTES) {
    throw new Error("Ukuran gambar terlalu besar.");
  }

  return buffer;
}

function requireToken(req, res, next) {
  if (!TOKEN) {
    return next();
  }

  if (req.headers.authorization !== `Bearer ${TOKEN}`) {
    return res.status(401).json({ success: false, message: "Unauthorized" });
  }

  return next();
}

app.get("/status", (_req, res) => {
  res.json({ ready: isReady });
});

app.post("/send", requireToken, async (req, res) => {
  const { to, message, image_url: imageUrl, image } = req.body || {};

  if (!to || !message) {
    return res
      .status(422)
      .json({ success: false, message: "Field 'to' dan 'message' wajib diisi." });
  }

  if (!isReady || !sock) {
    return res.status(503).json({ success: false, message: "WhatsApp belum siap." });
  }

  try {
    const jid = `${String(to).replace(/\D/g, "")}@s.whatsapp.net`;
    const imageBuffer = await resolveImage(image, imageUrl);

    if (imageBuffer) {
      await sendWithRetry(() =>
        sock.sendMessage(jid, { image: imageBuffer, caption: message })
      );
    } else {
      await sendWithRetry(() => sock.sendMessage(jid, { text: message }));
    }

    console.log("✅ Pesan terkirim ke", to);

    return res.json({ success: true });
  } catch (err) {
    console.error("❌ Gagal mengirim pesan:", err.message);

    return res.status(500).json({ success: false, message: err.message });
  }
});

process.on("uncaughtException", (err) => {
  console.error("Uncaught Exception:", err);
});

process.on("unhandledRejection", (err) => {
  console.error("Unhandled Rejection:", err);
});

startSock().then(() => {
  app.listen(PORT, "127.0.0.1", () => {
    console.log(`🚀 wa-service berjalan di http://127.0.0.1:${PORT}`);
  });
});
