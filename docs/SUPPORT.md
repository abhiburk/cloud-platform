# Help and ticket support

Customers ask for help with tickets; staff answer them. Built in pieces:

1. **Tickets** (customer side): open, reply, files, resolve. Built.
2. **Staff queue** in admin: assignment, replies, internal notes, saved replies, status. Built.
3. **Response targets** from the organization's support plan (Marketplace → Services, group `support`). Built.
4. **Help guides**: articles staff write, in the topic cards and search, and suggested on New ticket. Built.
5. **Notifications**: email and in-app on replies and status changes. Built.

## 1. Tickets

**Screens** (design B with C's help panel, canvas "Help & ticket support"):

- **Support** (`/support`, menu): a "How can we help?" panel (search, the organization's support plan, New ticket),
  then *Your tickets*: the list (Open, Waiting on you, Resolved, with counts) and the chosen conversation beside it.
  On a phone, the list or the conversation, with "All tickets" back.
- **New ticket** (`/support/new`): what it is about (Machines, Network, Storage, Billing, Account, Something else),
  which machine (for the first three) or an invoice or reference (the others), subject, priority (Low, Normal, High,
  Urgent), what happened, up to five files. `?category=` and `?machine=` prefill it.
- **A ticket** (`/support/{id}`): the conversation (yours on the right, ours on the left, files as links), a reply
  box with files, and *Mark as resolved*. Replying to a resolved ticket opens it again.

**Rules**

- Every member of the organization can open, read and answer its tickets; nobody else learns they exist (404).
- Status: `open` (our turn), `waiting_on_customer` (staff answered), `resolved`. A customer reply makes it `open`.
- Numbers are `T-1001`, `T-1002`… across the platform (a database sequence).
- Files: png, jpg, gif, webp, pdf, txt, log, csv, json, zip; 10 MB each, five per message. Kept on the private disk
  under `support/{ticket}/`, served only through the API to members of the ticket's organization, with `nosniff`.
- Staff internal notes (piece 2) are messages with `internal`; customers never see them or their files.

**API** (`/api/v1/organizations/{org}/support`)

| | |
|---|---|
| `GET /tickets?status=active\|open\|waiting_on_customer\|resolved&q=` | newest activity first, with a one-line preview and counts per status |
| `POST /tickets` (multipart) | `subject, category, priority, body, machine_id?, reference?, files[]` |
| `GET /tickets/{id}` | the ticket and its conversation |
| `POST /tickets/{id}/replies` (multipart) | `body, files[]` |
| `POST /tickets/{id}/resolve` | |
| `GET /attachments/{id}` | the file (download) |

## 2. Staff queue

Admin → Support:

- **Tickets**: the queue, *Our turn* first (the menu badge counts them); filters for status, priority, category and
  who it is assigned to (me, nobody). Each row: subject, number and organization, category, priority, status,
  assignee, and when the last message came and from whom.
- **A ticket**: its details and the whole conversation, internal notes marked; files open behind the panel's
  sign-in (two-factor included). Actions:
  - **Reply**: start from a saved reply or write one; files; then *wait for the customer* (default), *mark as
    resolved*, or *keep it with us*. Answering assigns the ticket to you if nobody had it.
  - **Internal note**: staff only; never shown to the customer, nor its files.
  - **Assign**: any active staff member, or nobody.
  - **Status & priority**.
- **Saved replies**: title and text; `{{name}}` becomes the first name of whoever opened the ticket.

Staff messages carry the staff member's name; the customer sees it as "Name (support)".

## 3. Response targets

- **Admin → Support → Response targets**: support hours (time zone, open days, opening and closing time) and one row
  of targets per plan: *Standard (no plan)*, required, and any support service (group `support`). Each row: hours
  to the first answer for low and normal, high, and urgent tickets, counted in support hours or around the clock.
- **The clock**: a customer message starts it (opening a ticket, or replying when it wasn't our turn); a staff
  answer stops it, so it never runs while a ticket waits on the customer. "Keep it with us" starts it again from
  the answer. A priority change by staff recomputes it from the customer's last message. Resolving stops it.
- The ticket keeps the target it was given (plan, minutes, around the clock), so changing the targets affects new
  messages only. `first_response_at` records the first staff answer.
- **Customers** see their plan and its answer time on Support, the times per urgency on New ticket, and on a
  ticket "We aim to answer by …", then "First answer in … (target: …)".
- **Staff**: the queue sorts by *Answer by* (soonest first), red when overdue, amber within the hour, with a filter
  for both; the menu badge turns red when any ticket is overdue.

## 4. Help guides

- **Admin → Support → Help guides**: title, address (slug), topic, one-line summary, the guide in Markdown, order,
  *Published*. **Help topics**: name, address, description, order, and the ticket category its guides are
  suggested for. A topic with guides can't be deleted.
- Markdown is rendered on the server with HTML stripped and unsafe links (`javascript:`, `data:`) removed, so a
  guide can never run code in the portal.
- **Customers** (anyone signed in): topic cards on Support (only topics with published guides); the "How can we
  help?" search finds guides (every word must match; a title match first) and filters tickets; a topic page lists
  its guides; a guide page shows the guide, *Open a ticket* (its topic's category prefilled) and more on the topic.
  **New ticket** suggests guides by the subject's words, then by the chosen category.
- Fresh installs get six topics (Virtual machines, Networking, Storage & snapshots, Billing & wallet, Marketplace
  apps, Account & team) and no guides.

| | |
|---|---|
| `GET /api/v1/help/topics` | topics with published guides, and how many |
| `GET /api/v1/help/articles?topic=&q=&category=&limit=` | published guides |
| `GET /api/v1/help/articles/{slug}` | one guide: `html`, `ticket_category`, `related` |

## 5. Notifications

- **Customers** (category *Support*, on until turned off per organization in notification settings): a staff reply
  ("T-1001: Asha replied", with the start of the reply), and staff resolving a ticket. In the inbox and by email,
  to whoever opened the ticket (else the organization's members). Internal notes never notify.
- **Staff** (email, linking to the ticket in admin): a new ticket and a customer reply go to the assignee, else to
  every active staff member; `platform:support:targets` (every five minutes) tells them once when an answer is due
  within 30 minutes and once when it is overdue. A new customer message starts a new clock, so they hear again.
