# Marketplace (plan, 2026-12-02, revised)

Ready-made machines: an image plus a startup script that installs software on the machine's first boot (cPanel/WHM,
Plesk, WordPress, Docker, LAMP…). Staff set them up in the portal admin; customers pick one when they create a
machine. **We manage nothing after the install**: no partner accounts, no licences issued or billed by us. A
licence the software needs (cPanel, Plesk) is the customer's own, bought from the vendor and entered on the machine
as the vendor asks. Nothing here depends on CloudStack: the script is handed to the cloud provider as user data.

## 1. What staff set up (admin → Marketplace)

An **app**:

- **Content:** name, logo, short and long description, category (Control panels, CMS, Developer tools, Databases…).
- **Image:** the catalogue image (template) it runs on; one app may offer several (e.g. AlmaLinux 9 or Rocky 9).
- **Startup script (user data):** the shell script or cloud-config run once at first boot. It may use a few
  placeholders filled per machine: `{{machine_name}}`, `{{hostname}}`, `{{public_ip}}`, `{{organization}}`.
- **Requirements:** smallest size (vCPUs, memory, disk), needs a public IPv4, ports it opens (shown to the customer;
  firewall comes with N2).
- **After install:** what the customer sees on the machine once it runs, e.g. "WHM: https://{{public_ip}}:2087,
  user root", "about 30 minutes to finish installing", "enter your cPanel licence in WHM".
- **Enabled or not**, and its order. Disabled apps keep working on machines already made from them.

Scripts are staff-written and run as root on customers' machines, so only staff with the admin's catalogue
permission can edit them. Every change is kept (a version per save) and each machine records the version it got.

## 1a. Template settings (on every catalogue image, built first)

What each template supports, set by staff in admin → Images → Template. Empty fields fall back to the defaults for its
OS family, so existing images behave as before:

| Setting | Default | Used for |
|---|---|---|
| OS version | — | Shown to customers |
| Default username | root / Administrator | Sign-in details, the SSH key's user, password notices |
| Sign in with, port | SSH 22 / RDP 3389 | The machine's Connect panel (`ssh -p …`, the RDP address) |
| Password set at creation | no / yes (Windows) | A password is generated, shown once and never kept; no SSH key is then asked for |
| Password can be reset | as above | The machine's "Reset password" action |
| SSH key | the cloud's key pair / not supported (Windows) | Key pair (CloudStack "SSH key enabled"), **through the startup script** (cloud-init `users` entry), or none |
| Runs a startup script | yes | Needed for apps and for keys through the script |

The startup script is built by `Compute\Application\UserData`. One part is sent as it is; several parts (the key, an
app's script) become a MIME multipart document, which both cloud-init and cloudbase-init read part by part.

## 2. What customers see

- **Marketplace** in the menu: categories, search, app cards (logo, one line, requirements).
- **App page**: description, requirements, what happens after install, then **Create a machine with it**.
- **Create machine**: an **Apps** tab beside **Images**. Choosing an app picks its image and hides sizes too small
  for it. The summary says "Installs cPanel & WHM at first boot". Billing is the machine's, as today: apps are free.
- **Machine page**: the app it was made from, and its after-install notes (with the machine's IP filled in).
  "Installing" until the machine has run for the app's stated time; we do not read the machine's state.

## 3. How it works

- `CloudProvider::deployVirtualMachine` gains `userData` (base64 cloud-init, as CloudStack's `deployVirtualMachine`
  takes it). The simulated provider records it. The CloudStack driver passes it on when it is built.
- The portal fills the placeholders, stores the exact script sent (hashed) with the machine and the app version, and
  never logs it to customers.
- Limits are unchanged: an app machine is a machine.

## 4. Slices

| Slice | Contents |
|---|---|
| **MP1 Apps in the admin** | Tables (apps, app images, versions); admin screens; script validation (size, cloud-config or shell); design variants of the storefront first |
| **MP2 Marketplace and create** | Marketplace and app pages; Apps tab on create-machine with requirements enforced; user data through the provider contract (simulated); machine records app and version |
| **MP3 After install** | Machine page app panel and notes; tests on the simulator; docs |

## 5. Decisions (my recommendation; confirm or change)

1. **Name**: "Marketplace".
2. **Apps are free**; licences are the customer's own (bring your own licence).
3. **Only at creation**: no installing apps on existing machines.
4. **Script format**: cloud-init (`#cloud-config` or a `#!` shell script), up to 16 KB (CloudStack's user-data limit
   is 32 KB with base64).

## 6. As built (backend and admin, 2026-12-02)

- Module `Marketplace`: `marketplace_apps`, `marketplace_app_images` (by image name), `marketplace_app_versions`
  (append-only; a changed script is a new version); `machines.marketplace_app_id` / `marketplace_app_version`.
- Admin → Catalog → **Marketplace apps**: content, images it runs on, minimum vCPUs, memory and disk, needs a
  public IPv4, the startup script (checked: `#cloud-config`, `#!`, `#ps1…` or `<powershell>`, at most 16 KB), install
  time, ports, after-install notes.
- API: `GET …/marketplace/apps` lists only apps that can be made now (enabled, a script, an offered image that runs
  startup scripts). `GET …/marketplace/apps/{slug}` gives one app. Creating a machine takes `app_id`: it is checked
  against the image, size, boot disk and public IP (refused on `app_id` with the reason). The script is filled in
  (`{{machine_name}}`, `{{hostname}}`, `{{username}}`, `{{organization}}`) and sent with any SSH-key part as user data.
- The machine's own page carries `app`: name, logo, version, ports, after-install notes filled in (`{{public_ip}}`,
  `{{username}}`, `{{machine_name}}`), and `installing` until its stated time after it started. Lists carry only
  the app's id.
- Customer screens (design A, an app grid): `/marketplace` (search, category chips, a card per app), `/marketplace/{slug}`
  (about, after-install steps, needs, ports), an Apps tab beside Operating systems on the create page (`?app=slug`
  preselects; choosing an app picks its image, turns on the public IPv4 it needs and greys out sizes too small), and
  an App panel on the machine's page with the filled-in steps and "Installing · ready about …".
