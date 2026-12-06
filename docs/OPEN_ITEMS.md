# Open items (2026-12-02)

Everything still open before networking (N2/N3) and the services section outside compute ("Store", later). Done in
this order, each its own commit.

| # | Item | Notes |
|---|---|---|
| 1 | ✓ Change billing of volumes and networks (now or at term end); a machine's boot disk switches with the machine | done |
| 2 | ✓ Paid monthly: a smaller size scheduled for the year's end; the exact new instalment before a resize | done |
| 3 | ✓ Search invoices and payments (server-side) | done: CloudBill `q` |
| 4 | ✓ Monthly budget alert | done: CloudBill budgets, Costs page card |
| 5 | ✓ Notices when volumes and networks finish or fail | done: to the creator |
| 6 | ✓ Email link to cancel closing an organization | done |
| 7 | Projects: ✓ SSH keys per project (7a); ✓ moving resources (7b); ✓ project members (7c); ✓ per-project limits (7d) | C2 follow-up |
| 8 | Machines: ✓ reset the Windows password (8a); ✓ volume snapshots (8b) | |
| 9 | ✓ Coupons and discounts in the portal: redeem a coupon, see active discounts and promotional credits | CloudBill has them (docs/DISCOUNTS.md); staff create them in CloudBill |
| 10 | Enforcement and collections: ✓ carry out CloudBill's requests (10a); ✓ customer banner and disabled buttons (10b); ✓ reminders and overdue invoices (10c); ✓ staff view (10d) | CUSTOMER_PLAN "Enforcement" |
| 11 | ✓ Collections seen end to end: debit notes listed, payable and counted as due; reminder wording by due day | CloudBill 07a6849 (debit-note pay link) |
| 12 | ✓ Trial credit: asked for once identity is verified, once per person (keyed hash); banner, reminders, notices | CloudBill ADR-0060 |
| — | Auto top-up | blocked on Razorpay |


## Next plan (2026-12-06): decisions

The order of work and the owner's choices (open items list of 2026-12-06):

1. ✓ B7, B1, B2: quick fixes, the portal deployable (docs/DEPLOYMENT.md), CI.
2. ✓ B3, B4: an end-to-end test across both apps; a security pass.
3. ✓ A3 (staff create an organization for a customer), then ✓ A4 (alerts on machine metrics: **email and inbox only**; docs/MACHINE_ALERTS.md).
4. ✓ A1 **object storage** (docs/OBJECT_STORAGE.md), A2 **machine autoscaling**: both built, each researched, planned, built and billed as Kubernetes was.
5. ✓ B5, B6: CloudBill's tenant move (ADR-0067), backup/restore drill and load test (CloudBill docs/BACKUP_AND_RESTORE.md, docs/LOAD_TESTING.md), done 2026-12-06.

Not now: **IPv6 (skipped)**; e-invoicing, Razorpay recurring and auto top-up, settlement reconciliation (outside
dependencies). Deployment target: **one server running both apps** (each with its own Docker Compose stack).
