# Edson Prucka • Norwell Smart Data Management System

**Official System Documentation** · Version 1.0 · December 2026
Office: Cham Towers, Kampala Road, Room 159, Level 1 · https://edsonprucka.com

> A visual walkthrough of every screen is in [`docs/views.html`](./views.html). Open it in any browser.

---

## Table of Contents

1. [System Overview](#1-system-overview)
2. [Architecture](#2-architecture)
3. [User Roles & Permissions](#3-user-roles--permissions)
4. [Public Website Views](#4-public-website-views)
5. [Authentication & Staff OTP](#5-authentication--staff-otp)
6. [Admin Portal Views](#6-admin-portal-views)
7. [WhatsApp Smart Bot (Norwell Group)](#7-whatsapp-smart-bot-norwell-group)
8. [Email Center (Resend)](#8-email-center-resend)
9. [Automated Jobs (Cron)](#9-automated-jobs-cron)
10. [API Reference](#10-api-reference)
11. [Database Tables](#11-database-tables)
12. [Configuration (.env)](#12-configuration-env)
13. [Deployment & Operations](#13-deployment--operations)
14. [Troubleshooting](#14-troubleshooting)

---

## 1. System Overview

The Norwell Smart Data Management System runs the Edson Prucka business end to end:

| Area | What it does |
|---|---|
| **Public website** | Brand site, product store, clinic booking (UGX 250,000), masterclasses, blog, gallery, events & tickets |
| **Distributor portal** | Norland members view their BV, downlines, and masterclass vault |
| **Admin portal** | Inventory, POS, clinic, payments, payroll, shifts, email campaigns, DataLogs |
| **WhatsApp bot** | Sends daily Close-of-Business (COB) reports, bill reminders, and answers commands in the **Norwell** group, including stock updates when power is out |
| **Email (Resend)** | Welcome emails, staff OTPs, campaign broadcasts, and the 7:00 AM EAT report, sent from `info@edsonprucka.com` |

All times in the system use **East Africa Time (EAT, UTC+3, `Africa/Nairobi`)**, whatever the server timezone is.

---

## 2. Architecture

```mermaid
flowchart LR
  subgraph Browser
    PUB["Public Site<br/>index / shop / clinic"]
    ADM["Admin Portal<br/>admin.html"]
    DIST["Distributor Portal<br/>mockup.html"]
  end
  subgraph VPS["VPS • edsonprucka.com"]
    API["api.php<br/>(PHP 8.4 / LiteSpeed)"]
    DB[("SQLite<br/>norland_dashboard.sqlite")]
    BOT["whatsapp-bot/server.js<br/>(Node + Baileys, 127.0.0.1:3001)"]
    CRON1["cron_daily_report.php<br/>07:00 EAT email"]
    CRON2["cron_cob_whatsapp.php<br/>COB WhatsApp"]
  end
  RES["Resend API<br/>info@edsonprucka.com"]
  WA["WhatsApp<br/>Norwell Group"]
  PAY["Paystack / ioTec<br/>Payments"]

  PUB --> API
  ADM --> API
  DIST --> API
  API --> DB
  API <--> BOT
  BOT <--> WA
  CRON1 --> DB
  CRON1 --> RES
  CRON2 --> DB
  CRON2 --> BOT
  API --> RES
  API --> PAY
```

**Key files**

| File | Purpose |
|---|---|
| `api.php` | Single JSON API (`?action=...`) for every frontend view |
| `config.php` | Reads `.env` and defines constants (DB, Resend, payments, WhatsApp) |
| `db_setup.php` | Creates and migrates database tables |
| `cron_daily_report.php` | 7:00 AM EAT Super Admin email digest |
| `cron_cob_whatsapp.php` | Daily COB report to the Norwell WhatsApp group |
| `whatsapp-bot/server.js` | Baileys WhatsApp bridge (QR, groups, send, incoming commands) |
| `frontend/api-client.js` | `NorwellApi.call()` helper and `NorwellCurrency` (UGX/USD) |

---

## 3. User Roles & Permissions

| Role | Sidebar tabs | Financial data | Notes |
|---|---|---|---|
| **superadmin** / **admin** | All tabs | ✅ Full | Only role that can add/register users. `edson@norwell.com` is exempt from staff OTP |
| **manager** | Clinic, POS, Inventory, Payments, Payroll, WhatsApp COB & Bills, Event Bookings | ✅ Full | Can dispense prescriptions and run payroll |
| **receptionist** | Clinic, POS, Inventory, Event Bookings | ❌ Hidden | Books appointments, collects the UGX 250,000 fee, runs POS, confirms daily stock. Cannot write blogs |
| **doctor** | Clinic only | ❌ Hidden | Diagnoses and requests prescriptions. Cannot use POS |
| **inventory_manager** | Inventory, POS | ❌ Hidden | |
| **event_manager** | Event Bookings | ❌ Hidden | Can also send email campaigns |
| **order_scheduler** | POS | ❌ Hidden | Schedules order delivery |
| **distributor** | Redirected to `mockup.html` | ❌ | Norland member portal |

**Financial data** means the payments ledger, payroll, inventory valuation, POS cash totals, and yesterday's sales. This is enforced on the server by `canViewFinancialData()` in `api.php` and on the client by `applyStaffRoleLanding()` in `admin.html`.

### Shift check-in

Every staff role except superadmin/admin must click **Check In & Start Shift** before system features unlock. **End Shift** closes the shift. Signing out ends any active shift automatically. Shifts are stored in `staff_shifts` and feed payroll hours, the COB report, and the WhatsApp `attendance` command.

---

## 4. Public Website Views

| Page | URL | Purpose |
|---|---|---|
| Home | `/frontend/index.html` | Hero, products, clinic booking card, events, blog, gallery, checkout modal |
| Shop | `/frontend/shop.html` | Product catalog with UGX/USD toggle |
| Product | `/frontend/product.html?code=...` | Single product details & add to cart |
| Clinic | `/frontend/clinic.html` | Book & pay for **Consultation + Full Checkup – UGX 250,000** (single fixed price, no tiers) |
| Masterclasses | `/frontend/masterclasses.html` | Masterclass vault (cluster-targeted videos) |
| Blog | `/frontend/blog.html` | Published leadership articles |
| Gallery | `/frontend/gallery.html` | Event & award photos |
| Paywall | `/frontend/paywall.html?reference=...` | Payment waiting / confirmation screen |
| Login | `/frontend/login.html` | Password & Google sign-in, staff OTP step |
| Distributor Portal | `/frontend/mockup.html` | Member dashboard (BV, downlines, vault) |

**Payments:** Paystack (card) and ioTec (Mobile Money / card) via `initiate_payment` → `payment_status` / `verify_payment`.

---

## 5. Authentication & Staff OTP

```mermaid
sequenceDiagram
  participant U as Staff User
  participant L as login.html
  participant A as api.php
  participant R as Resend
  U->>L: Email + password (or Google)
  L->>A: action=login
  alt Staff role (not edson@norwell.com)
    A->>R: Send 6-digit OTP (10 min expiry)
    A-->>L: status=otp_required, otp_token
    U->>L: Enter OTP
    L->>A: action=verify_staff_otp
    A-->>L: token + user -> admin.html
  else Distributor or edson@norwell.com
    A-->>L: token + user (no OTP)
  end
```

- OTPs are hashed (`password_hash`) in `staff_otp_challenges`, expire after **10 minutes**, and are limited to a few attempts.
- `resend_staff_otp` issues a fresh code.
- **Exception:** `edson@norwell.com` signs in without OTP (`requiresStaffOtp()`).
- New Norland members get a welcome email after registration.

---

## 6. Admin Portal Views

`/frontend/admin.html`. The active tab is saved in the URL hash (for example `admin.html#whatsapp`) and in `localStorage`, so **refreshing keeps you on the same page**.

### 6.1 Overview & Telemetry
| Tab | Hash | Description |
|---|---|---|
| Growth & Telemetry Overview | `#overview` | KPI cards (BV, team sales, downlines, videos), daily briefing, morning/evening stock verification |
| DataLogs Explorer | `#datalogs` | Full audit trail of logins, stock movements, payments, campaigns, WhatsApp actions |

### 6.2 Network & CRM
| Tab | Hash | Description |
|---|---|---|
| Downline Tree | `#downline` | Visual binary tree |
| Distributors Directory | `#distributors` | Member status, cluster (Graduate / Middle Level / High Potential), rank, BV, sales |
| Staff Users | `#staff-users` | Create staff, assign roles, suspend, delete (superadmin only) |

### 6.3 Commerce & Operations
| Tab | Hash | Description |
|---|---|---|
| Inventory | `#inventory` | Products, **Store Balance (Open / +Add / −Out)**, ± quick adjust (with confirmation dialog), **Set Open**, OCR stock-in, price/status toggles, valuation (financial roles only) |
| POS Terminal | `#pos` | Counter cash sales & Norland e-wallet variance. Receptionists can sell, but totals are hidden from non-financial roles |
| Payments | `#payments` | Paystack/ioTec ledger (financial roles only) |
| Hospital & Clinic | `#medical` | Appointments, check-in, UGX 250,000 fee collection, doctor diagnosis, prescriptions, dispensing (manager/superadmin) |
| Payroll & Shifts | `#payroll` | Payroll profiles (PAYE / NSSF, UG/KE), payroll runs, shift attendance, CSV export |
| **WhatsApp COB & Bills** | `#whatsapp` | QR link, Norwell group, COB schedule, Bills Payable calendar (see §7) |

### 6.4 Content, Events & Email
| Tab | Hash | Description |
|---|---|---|
| Email Center | `#emails` | Campaign composer (see §8), 7:00 AM EAT report, registered emails |
| Event Bookings | `#event-bookings` | Schedule events, ticket tiers, attendee passes |
| Masterclass Vault | `#vault` | Upload / embed videos with a target cluster |
| Blog Studio | `#blog` | MS Word-style editor and publishing |
| Gallery | `#gallery` | Upload event & award photos |

---

## 7. WhatsApp Smart Bot (Norwell Group)

### 7.1 Setup flow (Admin → `#whatsapp`)

1. **Scan QR** – Open WhatsApp → *Linked Devices* → *Link a device* and scan the QR code shown on the tab. The badge changes to **CONNECTED**.
2. **Create Group** – Enter the group name (default **Norwell**) and the first phone number(s), for example `256770000000`, then click **Create Group**. The bot posts the welcome guide into the group.
3. **Add Numbers** – Add more members at any time with **Add to Group**.
4. **COB Time** – Set the daily report time (default `18:00` EAT) and click **Save Time**. **Send COB Report Now** sends one immediately.
5. **Bills Payable** – Add recurring bills (Rent, Internet, Utilities, Payroll, Stock, Other) with:
   - **Amount (UGX)**
   - **Next Due Date** (calendar picker)
   - **Months** covered per payment (for example `7` for seven months of rent)
   - **Warn (d)** – how many days before the due date reminders start

   **Mark Paid** moves the next due date forward by the period (for example +7 months).

### 7.2 Daily COB report (automatic)

Sent once a day at the configured time by `cron_cob_whatsapp.php`:

```
*NORWELL COB OPERATIONS REPORT*
Date: 2026-12-06 (EAT) | Cham Towers Rm 159
--------------------------------
*1. SALES & FINANCIALS*      total tx, UGX/USD, POS cash, clinic fees
*2. STOCK POSITION*          closing units, valuation, +in / -out, low-stock list
*3. CLINIC VISITS*           patient visits, pending Rx
*4. STAFF ATTENDANCE*        • *Name* (role): In 08:02 • Out 17:30
*5. UPCOMING MASTERCLASSES & EVENTS*
*6. BILLS PAYABLE REMINDERS* due / overdue bills (only when due)
```

### 7.3 Group commands (type in the Norwell group)

The bot only answers messages from the linked Norwell group. Commands are not case-sensitive.

| Command | Reply |
|---|---|
| `hi`, `hello`, `help`, `menu`, `guide`, `norwell` | **Guide:** *"Hi, This is Norwell, Smart Data Management System."* followed by the command list |
| `financials` | Today's revenue, POS cash, clinic fees, cumulative revenue, stock valuation, active bills total |
| `attendance` | `• *{{Username}}* ({{role}}), clocked in at {{HH:MM}} • Out: {{HH:MM / Still Active}}` |
| `logs` | Last 12 system logs: `• *{{Username}}*, {{EVENT}} at {{YYYY-MM-DD HH:MM}} — {{description}}` |
| `stock` | Total units and low/out-of-stock products |
| `products` | Product codes with current stock (use these codes for stock commands) |
| `addstock CODE QTY [note]` | Adds stock. Example: `addstock NL-01 20 Restock during power outage` |
| `stockin CODE QTY [note]` | Same as `addstock` |
| `stockout CODE QTY [note]` | Deducts stock. Example: `stockout NL-01 2 Walk-in sale` |
| `bills` | All active bills with due dates and periods |
| `masterclasses` | Upcoming masterclasses & events |
| `cob` | The full COB report on demand |
| `docs`, `documentation`, `manual` | Links to `docs/views.html` and `docs/SYSTEM_DOCUMENTATION.md` plus a list of how-to topics |
| `how to <topic>` / `howto <topic>` | Step-by-step guide in chat + direct section link (e.g. `how to add stock`, `how to clinic`, `how to bills`, `how to pos`, `how to send email`, `how shifts work`) |
| `docs` / `documentation` / `manual` | Links to `views.html` + `SYSTEM_DOCUMENTATION.md` and a list of interactive `how to` topics |
| `how to <topic>` *(e.g. `how to add stock`, `how to clinic`, `how to bills`, `how to pos`, `how to send email`)* | Step-by-step instructions directly in WhatsApp chat + deep link to the matching visual guide section |

**Offline stock updates (e.g. when the lights are out):** `addstock` / `stockout` update `products`, write a `STOCK_IN` / `STOCK_OUT` row to `inventory_transactions` (reference `WA-YYYYMMDD-HHMMSS`, verified by `WhatsApp (<phone>)`), and log to DataLogs. The bot replies with the old → new balance. If the code is not exact, the bot tries to match by product name and lists options when several match.

### 7.4 Example conversation

```
You:     addstock NL-01 20 Restock
Norwell: ✅ Stock Added via WhatsApp
         • Product: Norland Ganoderma (NL-01)
         • Added (+): 20 unit(s)
         • Balance: 14 → 34 unit(s) (In Stock)
         • Ref: WA-20261206-113512 • Logged to Inventory & DataLogs
```

---

## 8. Email Center (Resend)

Sender: **`info@edsonprucka.com`** (domain verified on Resend). Campaigns are sent **immediately**. Only the daily report runs on a schedule.

| Field | Options |
|---|---|
| Campaign Type | Masterclass Reminder · Store & Clinic Spotlight · New Blog Update · Event Invitation & Tickets · General Announcement |
| Audience | All Registered · Distributors Only · Staff Only · Custom Email List |
| Target Cluster | All Clusters · Graduate · Middle Level · High Potential |
| Which Masterclass? | Uploaded videos plus curated cluster tracks. Adds a highlighted card with **Watch / Join Masterclass** and **Sign Up / Claim Seat** buttons |
| Which Blog Post? | Published posts. Adds the title, excerpt, and a **Read Full Article** button |
| Store block | Optional in-stock product list, Cham Towers address, **Browse Store & Order** and **Book Clinic Checkup** buttons |
| Subject / Message | **Optional.** The system writes them automatically from your selections. Leave them blank, or edit before sending |

A live counter shows how many recipients match the selected audience and cluster.

---

## 9. Automated Jobs (Cron)

Both scripts run **every minute** and check EAT time themselves, so they send once per day at the correct local time.

```cron
* * * * * /usr/local/lsws/lsphp84/bin/lsphp -q /www/wwwroot/edsonprucka.com/cron_daily_report.php >/dev/null 2>&1
* * * * * /usr/local/lsws/lsphp84/bin/lsphp -q /www/wwwroot/edsonprucka.com/cron_cob_whatsapp.php >/dev/null 2>&1
```

| Script | When | Sends | De-duplication key |
|---|---|---|---|
| `cron_daily_report.php` | 07:00 EAT | Email digest to the Super Admin (yesterday's sales, signups, closing stock, low stock) | `app_settings.last_eat_report_date` |
| `cron_cob_whatsapp.php` | Configurable (default 18:00 EAT) | COB report to the Norwell WhatsApp group | `app_settings.wa_last_cob_date` |

---

## 10. API Reference

All endpoints: `POST|GET /api.php?action=<name>` with JSON body and `Authorization: Bearer <token>` where required.

| Group | Actions |
|---|---|
| **Auth** | `login`, `google_login`, `verify_staff_otp`, `resend_staff_otp`, `register`, `logout`, `change_password` |
| **Shifts** | `shift_checkin`, `shift_checkout` |
| **Dashboard** | `dashboard`, `daily_briefing`, `fx_rate`, `refresh_fx_rate`, `countries`, `add_country` |
| **Inventory** | `products`, `inventory_analytics`, `save_product`, `upload_product_image`, `toggle_product_price`, `toggle_product_status`, `manual_stock_movement`, `apply_stock_movement`, `batch_stock_in`, `set_opening_stock`, `verify_stock_session`, `ocr_process_document` |
| **POS** | `pos_summary`, `pos_checkout` |
| **Payments** | `payment_config`, `initiate_payment`, `payment_status`, `verify_payment`, `sandbox_confirm_payment`, `payments`*, `schedule_order` |
| **Clinic** | `clinic_overview`, `schedule_appointment`, `update_appointment_status`, `collect_clinic_fee`, `submit_consultation`, `dispense_prescription` |
| **Payroll*** | `payroll_dashboard`, `save_payroll_profile`, `generate_payroll_run` |
| **Staff** | `staff_users`, `save_staff_user`, `change_user_role`, `toggle_user_status` |
| **Content** | `videos`, `embed_video`, `upload_video_chunk`, `delete_video`, `claim_masterclass`, `blog_posts`, `save_blog_post`, `delete_blog_post`, `upload_blog_image`, `gallery`, `add_gallery_item`, `delete_gallery_item`, `events`, `save_event`, `delete_event`, `event_bookings` |
| **Email** | `registered_emails`, `send_email_campaign`, `update_superadmin_email`, `run_daily_eat_report` |
| **WhatsApp*** | `wa_bot_status`, `wa_bot_connect`, `wa_bot_logout`, `wa_create_group`, `wa_add_group_members`, `wa_save_settings`, `wa_send_cob_now`, `wa_incoming_trigger` (bot only, `X-WA-Secret`) |
| **Bills*** | `save_bill_payable`, `mark_bill_paid`, `delete_bill_payable` |

\* Restricted to superadmin / admin / manager (`canViewFinancialData`).

---

## 11. Database Tables

| Table | Holds |
|---|---|
| `distributors` | All users (staff + members): role, cluster, BV, sales, status |
| `user_sessions` | Bearer tokens |
| `staff_otp_challenges` | Hashed staff OTPs |
| `staff_shifts` | Check-in / check-out, duration, status |
| `products` | Catalog, price, BV, `opening_stock`, `stock_added`, `units_sold`, `stock_quantity` |
| `inventory_transactions` | Every stock movement (OPENING_STOCK, STOCK_IN, STOCK_OUT, verifications, WhatsApp) |
| `payments` | Gateway, POS, and clinic payments |
| `medical_appointments`, `medical_prescriptions` | Clinic workflow |
| `payroll_profiles`, `payroll_runs`, `payroll_run_items` | Payroll |
| `bills_payable` | Recurring bills: `next_due_date`, `period_months`, `remind_days_before`, `last_paid_month` |
| `videos`, `blog_posts`, `gallery`, `events` | Content |
| `datalogs` | Audit trail (shown in DataLogs Explorer and the WhatsApp `logs` command) |
| `app_settings` | Key/value settings (report email, WhatsApp group JID, COB time, last-sent dates) |

### `staff_shifts` (SQLite)

```sql
CREATE TABLE IF NOT EXISTS staff_shifts (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    norland_id VARCHAR(32) NOT NULL,
    staff_name VARCHAR(120) NOT NULL,
    role VARCHAR(32) NOT NULL,
    shift_date VARCHAR(16) NOT NULL,
    checked_in_at VARCHAR(40) NOT NULL,
    checked_out_at VARCHAR(40) DEFAULT NULL,
    duration_minutes INT DEFAULT 0,
    notes TEXT DEFAULT NULL,
    status VARCHAR(20) NOT NULL DEFAULT 'ACTIVE',
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);
```

---

## 12. Configuration (.env)

| Key | Example / default | Purpose |
|---|---|---|
| `RESEND_API_KEY` | `re_...` | Resend email delivery |
| `RESEND_FROM_EMAIL` | `Edson Prucka <info@edsonprucka.com>` | Sender |
| `PAYSTACK_PUBLIC_KEY` / `PAYSTACK_SECRET_KEY` | | Card payments |
| `IOTECH_CLIENT_ID` / `IOTECH_CLIENT_SECRET` / `IOTECH_WALLET_ID` | | Mobile Money |
| `GOOGLE_CLIENT_ID` / `GOOGLE_CLIENT_SECRET` / `GOOGLE_REDIRECT_URI` | | Google sign-in |
| `UGX_TO_USD_RATE` | `4350` | Fallback FX rate (live rate is cached daily) |
| `UG_DELIVERY_FEE_UGX` | `10000` | Delivery fee |
| `WHATSAPP_BOT_URL` | `http://127.0.0.1:3001` | Where `api.php` reaches the bot |
| `WHATSAPP_BOT_SECRET` | random string | Shared secret between `api.php` and the bot |

**Bot process environment** (set when starting PM2):

| Variable | Default | Purpose |
|---|---|---|
| `WA_BOT_PORT` / `WA_BOT_HOST` | `3001` / `127.0.0.1` | Listen address (keep on localhost) |
| `WA_BOT_SECRET` | – | Must match `WHATSAPP_BOT_SECRET` |
| `WA_API_URL` | `https://edsonprucka.com/api.php` | Where incoming group commands are forwarded |

> [!CAUTION]
> Never commit `.env` or `whatsapp-bot/auth_info/` to Git. `auth_info` holds the linked WhatsApp session.

---

## 13. Deployment & Operations

```bash
# 1. Pull latest code
cd /www/wwwroot/edsonprucka.com
git pull origin main
chown www:www norland_dashboard.sqlite*

# 2. WhatsApp bot (Node 18+)
cd whatsapp-bot
npm install
WA_BOT_SECRET=change-me WA_API_URL=https://edsonprucka.com/api.php \
  pm2 start server.js --name norwell-wa --update-env
pm2 save

# 3. Cron (crontab -e) – see §9
```

**Running one-off PHP scripts on LiteSpeed:** `lsphp` does not support `-r`. Write the code to a file and run `/usr/local/lsws/lsphp84/bin/lsphp -q /tmp/script.php`.

---

## 14. Troubleshooting

| Symptom | Cause | Fix |
|---|---|---|
| WhatsApp tab shows **BOT OFFLINE** | Node bot not running | `pm2 restart norwell-wa`, then `curl -s http://127.0.0.1:3001/status` |
| `Connection closed (code=405, Connection Failure)` | Stale WhatsApp Web version or session | `git pull`, then `rm -rf auth_info node_modules package-lock.json && npm install && pm2 restart norwell-wa` (the bot uses `fetchLatestWaWebVersion`) |
| QR never appears | Bot stuck in `connecting` | Click **Reset / New QR**, check `pm2 logs norwell-wa` |
| Group commands get no reply | `WA_API_URL` wrong, secret mismatch, or the message is from another group | Check the bot env and that `wa_norwell_group_jid` matches the group |
| `0 emails sent: domain is not verified` | Sender domain not verified | Verify `edsonprucka.com` on Resend and set `RESEND_FROM_EMAIL` |
| Receptionist sees "Restricted" | Expected | Financial figures are for superadmin/manager only |
| Refresh returns to Overview | Old build | Pull latest. Tabs persist through the URL hash |
| `no such table` when running cleanup | Table not created yet on that server | Skip that statement or run `db_setup.php` first |
