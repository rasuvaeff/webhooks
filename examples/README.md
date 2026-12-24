# Examples

| Script | Shows | Needs server? |
|---|---|---|
| `signing.php` | Sign an outbound event: the headers a signer returns, with one secret and during a key rotation | No |
| `verification.php` | Verify an inbound webhook from its raw body and headers, a tampered body, replay protection | No |
| `delivery_tracking.php` | Track deliveries, retry policy | No |
| `claiming_worker.php` | Lease deliveries to one worker, skip backing-off ones | No |
| `dispatcher.php` | SSRF-safe WebhookDispatcher over `rasuvaeff/pinned-http-client` (PSR-18); a private host is refused as a failed attempt | No |
