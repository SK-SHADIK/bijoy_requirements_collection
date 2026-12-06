// Serves HRMS_Requirements.html and saves ticks/notes into the Postgres table hrms_requirements (credentials in .env).
// Start: node save-server.js     Open: http://localhost:8765
const http = require("http"), fs = require("fs"), path = require("path");
const PAGE = path.join(__dirname, "HRMS_Requirements.html");
const { Pool } = require("pg");
const env = {};
for (const l of fs.readFileSync(path.join(__dirname, ".env"), "utf8").split("\n")) {
  const m = l.match(/^\s*([A-Z_]+)\s*=\s*(.*?)\s*$/);
  if (m) env[m[1]] = m[2];
}
const pool = new Pool({ host: env.DB_HOST, port: Number(env.DB_PORT), database: env.DB_DATABASE, user: env.DB_USERNAME, password: env.DB_PASSWORD });
const ready = pool.query("CREATE TABLE IF NOT EXISTS hrms_requirements (id text PRIMARY KEY, record jsonb NOT NULL, updated_at timestamptz NOT NULL DEFAULT now())");
const load = async () => Object.fromEntries((await pool.query("SELECT id, record FROM hrms_requirements")).rows.map((r) => [r.id, r.record]));
const PORT = Number(process.argv[2]) || 8765;

function send(res, code, body, type = "application/json") {
  res.writeHead(code, { "Content-Type": type + "; charset=utf-8", "Cache-Control": "no-store" });
  res.end(body);
}

http.createServer(async (req, res) => {
  const host = (req.headers.host || "").split(":")[0];
  if (host !== "localhost" && host !== "127.0.0.1") return send(res, 403, "{}");
  try {
    await ready;
    if (req.method === "GET" && req.url === "/") return send(res, 200, fs.readFileSync(PAGE), "text/html");
    if (req.method === "GET" && req.url === "/data") return send(res, 200, JSON.stringify(await load()));
    if (req.method !== "POST" || req.url !== "/save" || req.headers["content-type"] !== "application/json")
      return send(res, 404, "{}");
  } catch (e) {
    console.error(e.message);
    return send(res, 500, "{}");
  }
  const chunks = [];
  let size = 0;
  req.on("data", (c) => ((size += c.length) > 1e6 ? req.destroy() : chunks.push(c)));
  req.on("end", async () => {
    const client = await pool.connect();
    try {
      // body: { id: record, or null to remove }
      const changes = JSON.parse(Buffer.concat(chunks).toString("utf8"));
      await client.query("BEGIN");
      for (const [id, rec] of Object.entries(changes)) {
        if (rec) await client.query("INSERT INTO hrms_requirements (id, record) VALUES ($1, $2) ON CONFLICT (id) DO UPDATE SET record = $2, updated_at = now()", [id, JSON.stringify(rec)]);
        else await client.query("DELETE FROM hrms_requirements WHERE id = $1", [id]);
      }
      await client.query("COMMIT");
      send(res, 200, JSON.stringify(await load()));
    } catch (e) {
      await client.query("ROLLBACK").catch(() => {});
      console.error(e.message);
      send(res, 500, "{}");
    } finally {
      client.release();
    }
  });
}).listen(PORT, "127.0.0.1", () => console.log(`http://localhost:${PORT} saving to Postgres ${env.DB_DATABASE}.hrms_requirements`));
