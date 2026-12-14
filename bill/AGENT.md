# BillCraft Micro AI

The browser loads billcraft-agent.js before billcraft-micro-ai.js. Existing API handlers, SQL, permissions and financial posting rules stay in BillCraft. There is no external language model or background polling requirement.

## Operator controls

Open the Micro AI optimizer for a snapshot of 64 recent requests, queue depth, pressure, errors, timeouts and the report pause switch. Pause stops selection of new report steps. A request already sent may finish. Existing API modes and learning preferences remain available. Server load is inferred from browser timings and status codes. Browser heap size appears in agentHealth() where supported. The middleware has no privileged database connection or server CPU probe.

Use the optimizer command `calc pnl gst stock` for a single combined report. For application code, each array is one backend call. Subsequent arrays wait for successful validation of the preceding response. Independent reads outside this queue can use the existing bounded runParallel facility.

```js
const agent = BillCraftMCP.reports;
const plan = [['pnl','gst'],['stock']];
const promise = agent.submit(plan, 'medium');
const results = await promise;
```

Use `agent.pause(true)`, `agent.pause(false)`, `agent.cancel(plan)` and `agent.status()` to control reports. Cancellation rejects the caller and suppresses follow-up work. It cannot roll back an HTTP request. Identical plans share one job and cancellation. The four priorities are critical, high, medium and low. Age promotes queued work every 15 seconds. Only safe report plans are journaled. Never send transactions to this scheduler.

The queue stores up to 24 plans in sessionStorage with a five-minute deadline, scoped to account, role, database and year. Reload in the same tab resumes unfinished plans from step one. Closing the tab or losing browser storage can lose the queue. Recovered results are available to a caller that joins the pending plan. There is no cross-device or post-completion result archive. No write payloads, session credentials or customer rows are written by the report scheduler. A blocked storage API leaves the queue in memory. The status field durable means a sessionStorage checkpoint succeeded.

Retries cover transient timeouts, 408, 429, 502, 503 and 504, at most twice per plan. HTTP pressure delays normal report work. Critical reads may bypass background suspension but still observe their own retry delay. Writes retain the existing API path and are never automatically replayed by this agent.

Learning stores at most 32 report timing profiles for 30 days and the latest 32 outcomes for seven days in localStorage. Version 1 timing keys identify the requested summary slices. Three validated successes can influence ordering within a priority. Incorrect responses lower confidence. Timing data cannot select a new tool, edit a rule or authorize a payment. Verified financial reports come from PHP. Different report steps can see different database revisions.

## External MCP clients

Run `D:\XAMPP\php\php.exe D:\XAMPP\htdocs\bill\agent.php` under an MCP host using stdio. Use PHP 8.1+ with curl and mbstring. The endpoint uses JSON-RPC, per-request metadata for 2026-07-28 and initialization for 2025-11-25 and 2025-06-18. It serves JSON responses without SSE. Discovery works without a database login. Tool execution requires an existing authorized session.

Provision the following environment values through the host's secret manager. Keep them out of the document root, logs, commands and source control.

| Setting | Purpose |
|---|---|
| BC_AGENT_SESSION | Dedicated, least-privileged BillCraft session key |
| BC_AGENT_CSRF | Matching CSRF token |
| BC_AGENT_FY | Authorized financial year such as FY 2026-27 |
| BC_AGENT_API_PORT | Trusted local Apache HTTP port, default 80. Only 127.0.0.1 and /bill/api.php are used |
| BC_AGENT_ROLE | Default aggregate access for db.report count and calc.split_summary. Set reader to additionally expose db.search and db.paginate |
| BC_AGENT_INVENTORY | Set 1 for local stdio access to the on-demand source inventory |
| BC_AGENT_STOP | Set 1 before starting to disable transport processing |

The host must refresh expired sessions. No passwords are collected. The policy resource reports backend and preview source revisions. Static inventory collects candidate function parameters and action references, including guards, without invoking them. Restart stdio after deploying changed PHP definitions. New capabilities need schema review and explicit allowlisting.

For private Streamable HTTP use the HTTPS endpoint /bill/agent.php. It is disabled by default. Configure BC_AGENT_HTTP=1 and a high-entropy BC_AGENT_TOKEN of at least 32 characters in a dedicated server environment. Pass it using the Authorization Bearer header. Configure the exact BC_AGENT_ORIGIN for browser clients. Requests with an Origin are denied by default. The web server must pass the Authorization header and report HTTPS on. Use a separate multi-worker backend for the loopback request.

One deployment binds one bearer secret to one BillCraft identity. Do not share it across users or expose this endpoint as a public OAuth service. Rotate both the bearer and backend session on revocation. Use an identity-aware gateway with per-user authorization for multi-user hosting. Creating bill/.agent-stop blocks subsequent transport messages. Stop running processes to interrupt an active call. The transport limits messages to 64 KiB and backend responses to 1 MiB with a 15-second timeout. Audit entries in the PHP error log contain the allowed tool name, outcome and duration. Returned text and rows are untrusted data.

## Verification

Run `node --test tests/*.test.cjs` using Node 22 and `D:\XAMPP\php\php.exe tests/agent-protocol.php` from the project root. These tests use fixtures. Verify real session expiry, TLS, accounting results and load in a separate authorized staging book before enabling remote access.
