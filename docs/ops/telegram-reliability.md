# TRIS Reliability — first stage

The read-only watchdog shares the existing administrator operations projection and lists each morning district independently. It sends no messages, restarts no services, releases no locks and does not change delivery records. Exit 0 = healthy; 1 = incident; 2 = incomplete/degraded. A process timeout, PHP failure or database outage is not healthy.

Before installation, run the focused tests and check the production revision. The unit templates assume /var/www/tris/current, /usr/bin/php and www-data; verify these against the actual scheduler service and change the templates if needed. Install only after a manual watchdog invocation under the actual application user works. Do not copy an old branch over the production release.

Review the output with journalctl -u tris-operations-watchdog.service -n 30 --no-pager. The timer is independent of Laravel Scheduler, not of the VPS or database. It records observations in journald; push alerts and automatic recovery are deliberately not implemented.

## Known gaps to investigate

- Morning digest: routes/console.php invokes mobility:digest once at 08:00. Its journal records expected/attempted/accepted but the morning sender does not claim the expected operation atomically before sending. Do not rerun all five blindly: a lost response may conceal a successful send.
- OKS: the due occurrence is reserved only inside the configured grace window. Missing the window, queue dispatch errors and terminal skipped deliveries require different remedies. Never reset a sent or uncertain delivery to pending.
- Work polling: command and scheduler each have locks. Do not force-release either unless the original process is proven stopped and new polling is prevented. Existing polling confirms only completed update batches.
- Next: verify current production journal and scheduler logs, add tested atomic morning claims and bounded recovery, then separate poll ownership and incident notifications. Do not treat this read-only stage as automatic repair.
