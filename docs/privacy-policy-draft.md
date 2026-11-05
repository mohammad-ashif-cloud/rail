# RailVerse privacy policy: DRAFT

> **Status: draft for legal review, not published.** Written 2026-11-05 from the code on `main` (d86a032), updated the
> same day for account deletion, shortened IPs in access logs and 90-day notification retention.
> Items in [square brackets] must be filled in by the owner. "Notes for the reviewer" at the end lists the open legal
> questions and the gaps in the product that this policy depends on. Do not publish until those are resolved.

---

## RailVerse privacy policy

**Last updated:** [date of publication]

RailVerse ("we") shows Indian train running status, a live map and on-board journey tools on [website domain] and in
the RailVerse Android app. This policy explains what personal data we handle, why, how long we keep it and what you
can do about it. It is written for the Digital Personal Data Protection Act, 2023 (DPDP Act).

**Who is responsible:** [owner's full name or company], [postal address]. Contact for anything in this policy,
including complaints: [privacy contact email]. [Grievance officer name, if required.]

### 1. The short version

- You can use RailVerse without an account. Most features don't need any personal data.
- Your on-board journey, GPS position and destination alarm stay **on your device** unless you turn on sharing.
- If you choose to share your train's position, it is sent **without your name or account**, and your individual
  points are **deleted after one hour**.
- We never sell your data, show ads, or use analytics or advertising trackers.

### 2. What we collect, and why

#### 2.1 When you visit the website or use the app (everyone)

| Data | Why | Kept |
|---|---|---|
| Your IP address, with each request | Protecting the service against abuse (rate limits) | Only in memory, for minutes |
| A shortened IP address (the last part removed, so it no longer identifies your connection), the page requested and your browser or app type, in our web server's access log | Keeping the service running and fixing problems | Until the log is rotated: at most about 100 MB of log per server, typically [a few weeks] |

We use no analytics, advertising or tracking cookies.

#### 2.2 If you create an account (optional)

| Data | Why | Kept |
|---|---|---|
| Name, email address, password (stored only as a one-way hash) | Signing in | Until you delete your account |
| A sign-in cookie on the website (`httpOnly`, cannot be read by scripts) and a sign-in token | Keeping you signed in | 30 days, or until you sign out |
| Trains you save, and the alerts you set (train, station, alert type, threshold) | Showing your trains and sending the alerts you asked for | Until you delete them or your account |
| Alerts we sent you (in-app notifications) | Your alert history | 90 days |

#### 2.3 Push notifications (optional, account needed)

If you allow notifications for journey alerts, your browser or phone gives us a **push address** and encryption keys
for it, which we store together with your browser type. Messages travel through your browser's or phone's push
service (for example Google's for Chrome and Android, Mozilla's for Firefox or Apple's for Safari), which can see when
a message is delivered but not what it says (messages are encrypted). Turn notifications off in the app or your
browser at any time; we delete push addresses that stop working.

#### 2.4 PNR status

When you look up a PNR, we send the PNR number to the railway data service we use to get the status, and show you the
answer. **We do not store or log your PNR or booking details.**

#### 2.5 On-board tracking and the destination alarm (on your device)

"Save for offline", GPS tracking on the On-board page and the destination alarm work **on your device**. The saved
journey, your GPS positions and your alarm are kept in your browser's or app's storage and are **not sent to us**.
Delete a saved journey on the On-board page to remove it.

In the Android app, tracking can continue with the screen off. Android then shows a notification for as long as it
runs. The app uses your phone's **location** permission for GPS and **notification** permission for the alarm.

#### 2.6 Sharing your train's position (optional, off unless you turn it on)

On the On-board page you can choose to share your train's position with other passengers, for one journey at a time.
While sharing is on, GPS tracking is running and you are online, your phone sends about every 30 seconds:

- the train number and journey date;
- your GPS position, its accuracy, your speed and the time;
- whether Android reports the position as coming from a "mock location" app;
- a random code created when you turn sharing on. It links the points of that journey to each other, but not to you,
  your account or your phone. A new code is created each time you turn sharing on;
- **in the Android app only:** the identifiers of the mobile network towers your phone sees at that moment (network
  code, area code and tower number). These identify network equipment, not you, your phone or your SIM.

We do **not** receive your name, account, contacts or a device identifier with these points.

What we do with them:

- **Your points** are used to show the train's position to other users (combined with other passengers' points) and
  are **deleted after one hour**. Nobody else can see your individual points or your track.
- **Mobile tower identifiers:** for each tower we keep only a running total: how many shared points it was seen
  from, the average and the outer limits of where it was seen, and the last **day** it was seen. Nothing in it links
  back to you, your journey or the time of day. We keep these totals so that the app can later show an approximate
  position when GPS has no signal (always marked as approximate). They describe the mobile network, not people, and
  are kept indefinitely.

Turn sharing off at any time on the On-board page; nothing more is sent from then on.

#### 2.7 Approximate position from the mobile network (Android app, on your device)

When you save a journey in the app, it also downloads the list of mobile towers known along that route. If GPS has no
usable signal during your journey, the app compares the towers your phone sees with that list **on your phone** to show
an approximate position. Nothing about this is sent to us.

### 3. Who else receives data

- **Railway data service:** your PNR number when you look one up (section 2.4). For train status, no personal data is
  sent. [Name the provider here if the reviewer decides it is required, see reviewer note D.]
- **Push services** (section 2.3), only if you turn on notifications.
- **Map tiles:** the map is drawn from tiles downloaded from [OpenFreeMap / our own server, see reviewer note E], which
  receives your IP address like any web server.
- **Our hosting provider:** [name, country] stores our servers and backups.

We do not sell personal data or share it for advertising.

### 4. How long we keep data

In short: shared GPS points 1 hour, sign-in tokens 30 days, in-app notifications 90 days, application error logs 14
days, web server access logs (with shortened IP addresses) until rotated, account data until you delete your account. Mobile tower totals are kept because they contain no personal data. Backups are overwritten after
[period].

### 5. Your rights

Under the DPDP Act you can ask us to tell you what personal data we hold about you, correct or complete it, delete it,
and nominate someone to exercise these rights if you die or cannot act. You can withdraw consent at any time, as
easily as you gave it (for example by turning sharing or notifications off). Withdrawing consent does not affect what
we did before.

- Delete saved trains, alerts and saved journeys yourself in the app.
- Delete your account yourself on the "My trains" page ("Delete my account", confirmed with your password). This
  immediately deletes your account, saved trains, alerts, notifications, notification settings and sign-ins. Journeys
  saved for offline use are on your device; remove them on the On-board page.
- For anything else, email [privacy contact email]. We will reply within [period].

If you are not satisfied with our reply, you can complain to the Data Protection Board of India.

Shared GPS points carry no name or account, so we cannot find "your" points afterwards. They are deleted within an
hour anyway.

### 6. Children

RailVerse accounts are for people aged 18 or over: when you create an account you confirm that you are, and we record
when you did. We do not knowingly keep accounts of children; if you believe a child has created one, contact us and we
will delete it. You can use RailVerse without an account at any age.

### 7. Security

Connections are encrypted (HTTPS). Passwords are stored only as one-way hashes. The website's sign-in cookie cannot be
read by scripts. Access to our servers is restricted to [owner]. No method is perfectly secure. If a breach affects
your personal data, we will inform you and the Data Protection Board as the law requires.

### 8. Changes

We will update this page when what we do with data changes and change the "last updated" date. For important changes
we will tell signed-in users in the app.

---

## Notes for the reviewer (not part of the policy)

Gaps in the product that the policy depends on (fix these, or change the wording above, before publishing):

- **A. Account deletion: done.** "Delete my account" on the My trains page (`POST /auth/delete-account`, password
  re-checked) deletes the user, tokens, password-reset tokens, saved trains, alerts, notifications and push
  subscriptions, and the browser's push subscription. Backups still hold the data until they are overwritten:
  state the backup period in section 4.
- **B. IP addresses in logs: done, check the wording.** Production nginx access logs record a shortened IP (last
  IPv4 byte zeroed; IPv6 cut after the third group) via `log_format anonymised` in `infra/nginx/prod.conf.template`.
  Docker rotates each container's log at 5 × 20 MB, so the retention depends on traffic rather than a fixed number
  of days; "[a few weeks]" in section 2.1 needs a figure from real traffic, or switch to time-based rotation on the
  VPS. Laravel's application log keeps 14 days (`LOG_DAILY_DAYS`) and does not record IPs. Rate-limit keys use the
  full IP in Redis and expire within minutes. Remaining: nginx **error** log lines can include the full client IP
  (nginx cannot shorten them); they are rare and rotate with the container log.
- **C. In-app notifications: done.** Deleted after 90 days by the daily `railverse:prune` job
  (`railverse.alerts.notification_retention_days`).
- **D. Naming the data provider.** The owner chose not to name the railway data provider on the website. The PNR
  lookup sends the PNR to it (RailRadar), so it acts as a processor. Decide whether the DPDP Act or its rules require
  naming processors in the notice.
- **E. Map tiles** currently come from OpenFreeMap (`tiles.openfreemap.org`), a third party that sees visitors' IPs.
  Self-hosting tiles is already planned before production; update section 3 accordingly.
- **F. Children: self-declaration added, please check it is enough.** Registration now requires ticking "I am 18 or
  older"; the API refuses registration without it and stores the time of the confirmation (`users.adult_confirmed_at`).
  DPDP requires *verifiable* parental consent for children; whether a self-declaration is a sufficient measure for an
  adults-only account on a low-risk service like this (no profiling, no ads) is the reviewer's call. Opt-in position
  sharing has no account and no age check; it sends no name or account.
- **G. Consent and notice in the app.** The DPDP Act requires a notice when consent is requested. The sharing switch
  already lists what is sent and kept (`ShareCard.tsx`) and the About page has a "Sharing your position" section;
  they should link to this policy once published. The Play Store also needs a privacy policy URL and a Data safety
  form matching this policy (location: approximate and precise, optional sharing, not linked to identity).
- **H. Hosting and transfers.** Fill in the hosting provider and country. Push services (Google, Mozilla, Apple)
  process push addresses outside India; check whether any transfer restrictions under DPDP apply.
- **I. Email.** The production configuration currently sends no emails (`MAIL_MAILER=log`). If password reset or
  verification emails are added, add the email service to section 3.
- **J. Mobile tower totals** are treated as non-personal (no contributor, journey or time; aggregated over every
  passenger). Please confirm this view, given that a tower seen by only one passenger reflects where that one person
  was on one day. Mitigation if needed: only start the totals once a tower has points from several journeys.
