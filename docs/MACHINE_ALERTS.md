# Machine alerts

Status: **built (2026-12-06)** (A4 of the plan in OPEN_ITEMS.md). Notices by email and inbox only (the owner's
decision); no webhooks or Slack.

## What customers get

On a machine's **Metrics** tab, under the charts, **Alerts**: up to 10 per machine, each

- watching **CPU**, **memory**, **boot disk used** (machines with a separate boot disk) as a percentage, or
  **outbound traffic** in Mbps;
- **above** a threshold (1–99 %, or Mbps) **for** 5, 10, 15, 30 or 60 minutes;
- on or paused.

Each shows **OK** or **Firing**; below them, the last 20 times one fired (peak reading, when it ended and why).

## How it works

- Readings are taken every 5 minutes (`platform:machines:metrics`); right after, every enabled alert is checked
  (`MachineAlerts::evaluateAll`).
- **Fires** when every reading in its window is above the threshold and there are enough of them to cover it (a
  10-minute alert needs 2 readings): once, recording an incident with its peak.
- **Resolves** when the latest reading is at or below the threshold, with a "back to normal" notice. A stopped
  machine has no readings: its firing alerts close quietly ("machine stopped"); changing an alert starts it afresh.
- **Who is told:** members who can manage resources in the machine's project (owners, admins, members of that
  project), through each person's notification preferences (Resources: email and/or inbox). Email templates
  `machine.alert_firing` and `machine.alert_resolved` (staff edit them under Notification templates).

## API

`GET|POST /api/v1/organizations/{org}/virtual-machines/{vm}/alerts`, `PUT|DELETE …/alerts/{alert}`
(`metric`, `threshold`, `duration_minutes`, `is_enabled`). Viewing needs `resources.view`, changing
`resources.manage`, within the member's projects.
