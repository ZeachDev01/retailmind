# Remote tunnel limits and performance measurements

Research for [#536](https://github.com/ZeachDev01/retailmind/issues/536), 2026-12-30. No application or tunnel traffic generated.

**Use existing timing records for remote experience and isolated staging on a controlled LAN for application capacity.** Provider quotas cannot establish a safe number of simultaneous RetailMind users.

## Provider limits

- **ngrok Free.** The [plan table](https://ngrok.com/docs/pricing-limits/free-plan-limits) lists 20,000 HTTP requests and 1 GB outbound per month (exhaustion returns HTTP 403), plus 4,000 HTTP requests per minute (excess returns 429). TCP connections have separate limits of 5,000 per month and 100 per minute. Free endpoints can stay online indefinitely. [HTTP connections](https://ngrok.com/docs/gateway/endpoints/http#limits-and-timeouts) have five-minute client and server idle limits and no overall round-trip deadline. The monthly transfer allowance gives no guaranteed throughput.
- **Cloudflare Quick.** A [Quick Tunnel](https://developers.cloudflare.com/tunnel/get-started/quick-tunnels/#limitations) allows 200 requests in flight at once, then returns 429. This counts outstanding requests across clients. There is no uptime guarantee or SSE support. The page gives no distinct timeout, monthly transfer budget or client connection quota.
- **Cloudflare named.** Each [connector replica](https://developers.cloudflare.com/tunnel/configuration/) opens four outbound links, up to 25 replicas and 100 links per tunnel. These links carry client traffic. Neither that count nor Quick's 200-request ceiling establishes a named tunnel user limit. The cited configuration guide gives no general HTTP request rate, monthly transfer quota or guaranteed bandwidth.
- **Published Cloudflare applications.** For proxied DNS, [CDN defaults](https://developers.cloudflare.com/fundamentals/reference/connection-limits/) include 125 seconds for proxy reads and 30 seconds for writes (524). Separately, [cloudflared defaults](https://developers.cloudflare.com/tunnel/reference/origin-parameters/) allow 30 seconds to connect to the origin and 10 seconds for TLS. The first applicable timeout wins. Private routes skip the CDN layer.

## Measurement decision

[ngrok terms](https://ngrok.com/tos) prohibit disruption of services or connected networks. I found no explicit Free load-test permission. [Cloudflare self-serve terms, sections 2.2.1 and 2.2.2](https://www.cloudflare.com/terms/) permit benchmarking but restrict undue burden, quota circumvention and scripts introduced into the services to generate automated requests. Disclosing benchmark results requires providing replication details and accepting reciprocal benchmarking and disclosure by Cloudflare. Verify the applicable agreement, especially for anonymous Quick use. Seek written provider clarification before any ambiguous automated or high-volume run.

For authorized future work, compare existing browser timings with matched origin logs by route and timestamp. Check provider error codes and quota records before attributing a 403, 429 or timeout to RetailMind. Keep unmatched failures unclassified. Measure application latency, errors and resource use separately on private staging with synthetic data and no tunnel. Report remote observations and staging capacity separately. Neither alone predicts end-to-end capacity.
