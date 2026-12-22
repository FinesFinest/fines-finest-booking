=== Fines Finest Booking ===
Contributors: finesfinest
Donate link: https://www.paypal.com/paypalme/finesfinest
Tags: booking, appointments, google calendar, google meet, gdpr
Requires at least: 6.0
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.9.1
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Appointment booking in your own design: Google Calendar sync, Google Meet, confirmation emails and Brevo. All data stays in your own database.

== Description ==

A lean booking plugin for solo professionals. Any number of appointment types, two-way sync with Google Calendar, an automatically created Google Meet link, emails you can edit with a calendar file attached, links for the client to cancel or reschedule. Contacts can go to Brevo if you want that.

All booking data lives in your own WordPress database. No third-party widget in the frontend, no consent banner needed, no iframe.

= Features =

* Several appointment types, each with its own duration, time windows and extra questions
* Buffer before and after the appointment, optionally entered in Google Calendar as blocked time; minimum notice, booking horizon, daily limit
* Availability is checked against any number of Google calendars
* Google Meet, phone or on site as the meeting place
* Up to thirteen emails in your own corporate design, eight to the client and five to you. You edit subject, heading and texts, with placeholders, a live preview and a test email
* Texts for all appointment types or for a single one. Each appointment type can have its own email language
* Reminder time per appointment type, from 5 minutes to 30 days before the appointment
* Cancellation link in the confirmation, the reminder and the rescheduled email. The slot is released at once
* Reschedule link: the client picks a new time without cancelling and booking again, up to five times per hour. You can allow a switch to another appointment type
* Bookings as requests: per appointment type, a booking can wait for your confirmation. The time is held, you confirm or decline by email or in the backend
* Enter appointments yourself, for example after a phone call, also outside your booking hours
* Optional email after the appointment, off by default, for example with a thank you and links to documents
* History per booking: what happened when, and which emails the mail server accepted
* You can cancel from the backend or from the link in the new booking and the rescheduled email to you, with a message to the client
* Calendar file in the confirmation, the rescheduled and the cancellation email to the client. The confirmation also has links to add the appointment to Google, Apple, Outlook or Microsoft 365 calendars
* Brevo: every booking becomes a contact. You choose the list it is added to. If you like, the emails to the client go out as your own Brevo templates
* GDPR: consent with timestamp, automatic deletion period, integration with the WordPress privacy tools
* Guided Google setup: a step-by-step assistant, checks for your entries before anyone signs in, and plain-language messages when Google refuses something

= Shortcodes =

`[ffbooking event="intro-call"]` embeds one appointment type.
`[ffbooking]` shows a choice when several appointment types are active.
`[ffbooking events="vaccination,follow-up"]` shows a choice of only these appointment types, in this order.
`[ffbooking ueberschrift="Pick your session"]` changes the heading above the choice. `ueberschrift=""` hides it.
`[ff_booking]`, the name used up to version 1.2.6, keeps working on existing pages.

= External services =

The plugin can talk to two external services and can show links to the calendars of Google and Microsoft. Nothing is sent until you connect them in the settings. The tab "About & feedback" in the settings contains plain links to wordpress.org, Google, PayPal and fines-finest.com. They send nothing until you click them. The link to the feedback form carries the plugin version (for example `?v=1.9.0`) and nothing else.

* **Google Calendar API** (Google LLC): reads busy times from the calendars you select, creates, changes and deletes calendar events for bookings and creates Google Meet links. Sent per booking: date and time, the client's name and email address and the appointment type. The event description contains the email address, the phone number if given, the answers to extra questions, the booking source and the address of your website. When you click "Check with Google" or "Check connection" in the setup assistant, or "Check and save" on the setup page of "Setup by link", the plugin also sends your own client ID and client secret to Google's sign-in service (oauth2.googleapis.com, accounts.google.com) to see whether Google accepts them. Nobody is signed in and no booking data is sent. While Google Calendar is connected, the plugin asks Google once an hour for the list of your calendars, so that it notices an ended connection even when nobody visits the booking page. No booking data is sent with it. [Terms](https://developers.google.com/terms), [Privacy](https://policies.google.com/privacy).
* **Brevo API** (Brevo SAS, api.brevo.com): used only if you enter an API key. [Terms](https://www.brevo.com/legal/termsofuse/), [Privacy](https://www.brevo.com/legal/privacypolicy/). What the plugin sends and when:
    * Checking the key, in the Brevo tab or on the setup page of "Setup by link": the plugin asks Brevo for the account details, the contact lists and the contact fields. "Test connection" and the setup page create missing contact fields: the two name fields if your account has none, FFB_TERMINTYP, FFB_TERMIN_AM, FFB_QUELLE, FFB_TERMIN_DATUM and FFB_STATUS. No booking data is sent with it.
    * After each confirmed booking (a request only once you confirm it, an appointment you enter yourself only if you tick the box): the client's name, email address and, if given, phone number are saved as a contact. If you selected a list, the contact is added to it. Without a list the contact is created anyway. The contact also gets the appointment type, the day of the appointment, the booking source, the day of the next open appointment (FFB_TERMIN_DATUM) and the status (FFB_STATUS). The status is stored in German, whatever the language of your website: "gebucht" (booked), "abgesagt" (cancelled) or "verschoben" (moved). If the person already has an earlier open appointment, appointment type, day and status describe that next appointment. After a cancellation or a reschedule the plugin updates these fields.
    * Brevo templates: as soon as an API key is saved, the plugin loads the list of your email templates when you open the settings or an appointment type. When you choose a template, the plugin checks it. "Create starter template in Brevo" creates a template in your account. Five emails to the client can use a template: confirmation, reminder, rescheduled, cancellation and the email after the appointment. The emails about requests and the emails to you are always sent by the plugin itself, so phone number, booking source and the answers to the extra questions are never part of a template email.
    * Sent per template email: the client's name, first name and email address, appointment type, date, time, the time in words (for example "tomorrow at 10:00"), duration, meeting place, video call link, cancellation link, reschedule link, the links for the Google, Apple, Outlook and Microsoft 365 calendars, the address of the booking page and the name of your website. The confirmation, the rescheduled and the cancellation email also carry a calendar file. The calendar links are only filled in the confirmation. The email after the appointment carries no calendar file, no cancellation link and no video call link. Once a booking has been moved, its emails also contain the previous appointment. The cancellation email also contains the message you wrote when you cancelled. Each email is tagged with "ffbooking" and the kind of email, so that you can find it in the Brevo logs.
    * A reminder that uses a template is handed to Brevo up to 72 hours ahead and waits there until it is sent. The plugin asks Brevo to delete it when the booking is cancelled, moved or erased with the WordPress privacy tools. The same happens when you switch the reminder off.
    * Brevo counts opens and clicks in these emails. According to Brevo, only the Enterprise plan can switch this off. The plugin cannot change it.
* **Google calendar link** (Google): the confirmation contains a link "Google" that opens Google Calendar on the web (calendar.google.com) with title, time, meeting place and description of the appointment prefilled. It is only a link. Nothing is sent to Google until the client clicks it. [Terms](https://policies.google.com/terms), [Privacy](https://policies.google.com/privacy).
* **Outlook and Microsoft 365 calendar links** (Microsoft): the confirmation contains the links "Outlook.com" (outlook.live.com) and "Outlook at work (Microsoft 365)" (outlook.office.com) that open Outlook on the web with the same details prefilled. They are only links. Nothing is sent to Microsoft until the client clicks one of them. [Terms](https://www.microsoft.com/servicesagreement), [Privacy](https://privacy.microsoft.com/privacystatement).

== Disclaimer ==

This plugin is free and provided without warranty. It sends emails and creates calendar entries, but it cannot prevent outages at WordPress, your hosting, Google or Brevo. If you use it, check bookings and reminders yourself and keep your own backups.

== Installation ==

1. Install the plugin from the directory or upload the ZIP under Plugins, Add New Plugin, Upload Plugin. Activate it.
2. Under Bookings, Settings enter your Google credentials and connect the account.
3. Under Bookings, Appointment types set up your times.
4. Put the shortcode on a page and enter that page's address in the settings.

A detailed setup guide in German, including the Google Cloud project, ships in the file docs/INSTALL.md. The same steps are shown in the help sections of the settings page.

== Frequently Asked Questions ==

= Why do I need my own Google project? =

Google only lets a website read and write a calendar after the website owner has registered the connection in a Google project. Using your own project keeps everything between your website and your Google account: no booking data, tokens or keys pass through the plugin author. It is free and takes about ten minutes. A step-by-step assistant on the settings page guides you through it and checks your entries before you connect.

= Does the plugin work without Google? =

Yes. Without a Google connection the plugin checks only its own bookings when it calculates free slots. Google adds the comparison with your calendars, the calendar entries and the Meet links.

= Where is the data stored? =

In three tables of your own WordPress database. Nothing is stored with the plugin author. Uninstalling deletes the tables and settings only if you tick that option in the settings first.

= What happens when a client cancels? =

The booking is marked as cancelled, the slot is free again, the Google Calendar event is deleted and a cancellation email goes out. You can cancel as well, from the bookings list or from the link in the new booking and the rescheduled email to you. A message for the client is optional.

= Can a client move an appointment? =

Yes. The emails contain a link "Reschedule". The client sees the booked appointment and picks a new time. The Google Calendar event moves along. It keeps its Meet link as long as the meeting place stays the same. The reminder is planned again and both of you get an email. Rescheduling works until the minimum notice of the appointment type. You can switch it off per appointment type and decide whether clients may switch to this appointment type.

= Can I confirm bookings before they are valid? =

Yes. Tick "Confirm bookings first" at the appointment type. A booking is then a request: the time is held, you get an email and confirm or decline it there or in the booking list. Only after your confirmation does the calendar entry, the Meet link and the confirmation email follow. If you do not answer within the deadline (72 hours by default, at the latest 12 hours before the appointment), the request expires and the person gets an email. If the appointment is less than 24 hours away, you have half of the remaining time. A minimum notice of a day or more leaves you enough time to decide. The person can withdraw the request. Appointments of such a type cannot be moved by the person.

= I changed "Confirm bookings first", and visitors still see the old booking page. Why? =

A page cache or CDN is still showing the stored version. Clear the page cache after you switch this setting on or off, and after every update of the plugin. In most cache plugins the button is in the admin bar at the top.

= Can I enter an appointment myself? =

Yes, with the button "Add appointment" above the booking list. The plugin warns when the time is outside your booking hours or clashes with your Google Calendar, you can still add it. It never accepts an overlap with another appointment in the plugin. The confirmation to the person is optional, and they become a Brevo contact only if you tick the box. Without the tick the plugin does not create or update a contact for this appointment, also not when it is cancelled or moved.

= Can the plugin send an email after the appointment? =

Yes, it is off by default. Switch it on under Settings, Emails, for all appointment types or for one, and set how long after the appointment it goes out (one day by default). You can switch it off for a single appointment in the booking list. A plain thank you with documents belongs to the appointment. Offers or a request for a review can count as advertising and may need consent.

= Can I write the emails myself? =

Yes, in the settings under Emails. Each email has a subject, a heading and a text above and below the appointment details. Placeholders such as {vorname} or {datum} insert the booking data. Logo, appointment details, the cancel and reschedule links and the footer are added by the plugin. So the confirmation, the reminder and the rescheduled email always contain a cancel link. With a Brevo API key you can use your own Brevo template for five of the emails to the client instead. If Brevo fails, the plugin email goes out.

= The test email landed in my spam folder. What can I do? =

The spam filter of the receiving mailbox decides, not the plugin. Send through a mail service that signs your domain (SPF, DKIM, DMARC) and use a sender address on your own domain. Then book once with an address from a testing service such as mail-tester.com to see how a real confirmation email scores. The plugin adds a plain-text version to every email it sends, which most filters expect.

= Why do cancellation links still work after I renamed the booking page? =

The plugin answers every link with the cancellation parameter itself. If the booking page is missing, renamed or password protected, it shows its own lean cancellation page.

= Can my customer connect Google and Brevo without sending me the credentials? =

Yes, with "Setup by link" in the settings. You send a link by email or copy it. Your customer opens it without a WordPress account, creates the Google project in their own Google account, enters the Brevo key and decides about all-day entries. You only see the status. The link works for one task and for a limited time, only its hash is stored. Your website must be reachable over https. Administrators of the site can still technically read stored keys, the link only keeps them out of emails and chats.

= How are the client secret and the Brevo API key protected? =

The settings page never shows them, not even in the page source. They are stored encrypted, together with the Google tokens. By default the key is a random value the plugin keeps in your database. For stronger protection add your own key to wp-config.php:

`define( 'FFBOOKING_ENCRYPTION_KEY', 'a long random value' );`

The plugin re-encrypts the stored values on the next page load. Keep the key: if it changes or disappears, the values can no longer be read and you enter them again. You can also put the credentials themselves into wp-config.php with `FFBOOKING_GOOGLE_CLIENT_SECRET` and `FFBOOKING_BREVO_API_KEY`. Then they are not stored in the database at all. Administrators of your site can always reach them, no plugin can prevent that.

= My website runs behind a proxy or CDN. Is there anything to do? =

The limit on booking attempts counts per visitor address, so a website behind a proxy or CDN should pass on the real visitor address, in the server configuration or with the filter `ffbooking_client_ip`.

== Screenshots ==

1. Day picker: visitors see the next bookable days with the number of free slots.
2. Free times for the chosen day, calculated from your time windows, buffers and Google calendars.
3. Booking form with name, email, optional phone, your own extra questions and the consent checkbox.
4. Confirmation: the appointment is booked, the email with the calendar file is on its way.
5. Appointment type: duration, interval, buffers and two time windows per weekday.
6. Bookings overview with contact details, source page and the answers to your questions.
7. Settings with the setup status: every open step links to the next action.

== Changelog ==

= 1.10.0 =
* Not released yet.
* Before you go back to version 1.9.x: confirm or decline all open requests. The older version does not know requests and treats their time as free.
* New: bookings as requests. With "Confirm bookings first" at an appointment type, a booking is held for your confirmation. You confirm or decline it from the email "New request" or in the booking list, with an optional message to the person. Google Calendar, Meet link, reminder and Brevo contact only follow after your confirmation.
* A request expires after the deadline (72 hours by default, per appointment type) and at the latest 12 hours before the appointment. If the appointment is less than 24 hours away, you have half of the remaining time. The person can withdraw it. At most three open requests per email address.
* New emails: "Request received", "Request declined", "Request expired" to the person, "New request" and "Request withdrawn" to you. You edit them like the others.
* The booking page says before sending that it is a request: "on request" at the appointment type, "Your preferred time" and a note above the button.
* The email "New request" never carries the person's address as the reply address, because it contains the link to decide. Its button "Reply" writes to the person without this link.
* If the email "New request" cannot be sent to you, a notice in the admin area shows how many requests are affected, with a link to them.
* Appointments of a type with requests cannot be moved by the person, only cancelled.
* Clear the page cache after the update and after you switch "Confirm bookings first" on or off.
* New: "Add appointment" above the booking list, for example after a phone call. Free times are suggested, any other time can be typed. The plugin warns outside your booking hours, under the minimum notice, over the daily limit or when Google Calendar has an entry. It never accepts an overlap with another appointment. You choose whether the person gets the confirmation and whether they become a Brevo contact. Without that tick nothing about the contact goes to Brevo, also not when the appointment is cancelled or moved. An internal note stays out of the emails and the calendar entry.
* New: an email after the appointment, off by default, per appointment type, one day after the end unless you change it. It can use your own Brevo template. You can switch it off for single appointments in the booking list.
* New: history per booking in the booking list, for example booked, confirmed, moved, cancelled, emails accepted or failed and problems with Google. Bookings made before 1.10 only show what is known.
* New: with your own sender address for notifications, the emails to you have a button "Reply" that writes to the person who booked. These emails then carry no reply address of the person, which some mail servers reject as spam.
* The test email now looks like the email "New booking", goes the same way and tells you which way it took.
* New: the confirmation has links to add the appointment to Google, Apple, Outlook and Microsoft 365 calendars. The attached calendar file works in any other calendar. Clients with a Gmail address do not get the Google link when the appointment is in your Google Calendar, because they are already a guest there. The link for Apple opens the calendar file on your own website, with the same key as the cancel link.
* New: placeholders {google_link}, {apple_link} and {microsoft365_link}, also for your own Brevo templates (GOOGLE_LINK, APPLE_LINK, MICROSOFT365_LINK). {outlook_link} works as before.
* New: setting "Logo in the emails" in the tab Emails. The logo can be at the bottom instead of the name of the website. The default is at the top, as before.
* The logo in the emails links to your website. The preview in the settings also shows it when your server only gives images to your own website.
* The booking list shows the source with the details, so name and email address have more room. On a phone, name, deadline and both buttons of a request are visible at once.
* The data export of the WordPress privacy tools contains the new booking details and the history. The suggested privacy policy text covers requests, the history, appointments entered by you and the email after the appointment.
* The limit for the calendar file and for the decision page only counts wrong keys. A valid link always works, also behind a proxy where all visitors share one address.
* For developers: the new filter ffbooking_request_rate_limit changes how many wrong keys an address may try on the decision page of a request in ten minutes. ffbooking_ics_rate_limit now does the same for the calendar file. The new filter ffbooking_hold_margin_hours changes how many hours before the appointment a request expires at the latest (12).
* The update adds new database columns and a table for the history. Existing bookings stay as they are, and nobody gets an email about a past appointment.

= 1.9.1 =
* New: when you change the short name (slug) of an appointment type, the old short name keeps working in shortcodes and booking links. After saving, a notice lists the published pages (up to 10) that still use an old short name, including pages built with Oxygen, and shows the new shortcode.
* New: setting "Public contact address". Visitors see this address on the booking page, in the note for browsers without JavaScript and in error messages. With a public contact address set, your notification address no longer appears in the page source. Empty keeps the previous behaviour.
* New: optional sender address and name for the emails to you (new booking, rescheduled, cancellation, Google connection alerts, technical notices). With an SMTP plugin that has its own connection for this address, these emails go out without the tracking of your newsletter service. If sending with this address fails, the plugin tries once more with the normal sender. Emails to clients are unchanged.
* Cleanup: the update removes leftover scheduled tasks from versions before 1.3.0.

= 1.9.0 =
* New: the Emails tab in the settings has an editor for seven emails: confirmation, reminder, rescheduled and cancellation to the client, new booking, rescheduled and cancellation to you. Each has a subject, a heading and a text above and below the appointment details, with placeholders, a live preview, a test email to yourself and "Reset to standard". Placeholders are forgiving: {Vorname} and {meet-link} work like {vorname} and {meet_link}. A single hyphen (-) in the text above or below the details leaves that text out.
* Texts apply to all appointment types or to a single one. Each appointment type can have its own language for the emails to the client.
* New look options for the emails: font, round or square corners and your own footer. The emails are easier to read on phones and keep their colours in dark mode.
* New: the reminder and the three emails to you can be switched off, for all appointment types or for one.
* New: reminder time per appointment type in hours and minutes, from 5 minutes to 30 days. The reminder task now runs every 15 minutes instead of once an hour.
* New: clients can reschedule. The emails contain a link "Reschedule". Before the change the page shows only first name, appointment type, date and time. Afterwards it shows the new appointment with its video call link. The Google Calendar event moves to the new time. It keeps its Meet link as long as the meeting place stays the same. Per appointment type you decide whether rescheduling is allowed and whether clients may switch to this type. A booking can be moved up to five times per hour. After the update rescheduling is on for all appointment types.
* New email "Rescheduled" to the client and to you, with the previous appointment. The email to the client carries an updated calendar file.
* New: cancel with a message. In the bookings list and from the link "Cancel appointment" in the new booking and the rescheduled email to you, you can write a message that appears in the cancellation email. You get no cancellation email for your own cancellations.
* New: Brevo templates. For each of the four emails to the client you can choose a template from your Brevo account, for all appointment types or for one. The plugin can create a starter template. If Brevo does not accept an email, the plugin email goes out. A template for confirmation, reminder and rescheduled must contain the cancellation link, otherwise it is not saved. Duplicating an appointment type copies its template choice.
* With a Brevo template the reminder is handed to Brevo up to 72 hours ahead, so it is sent on time even when nobody visits the website. It is deleted at Brevo when the booking is cancelled, moved or erased. The same happens when you switch the reminder off.
* Brevo contacts get two more fields for your own automations: FFB_TERMIN_DATUM (day of the next appointment) and FFB_STATUS. The status is stored in German: "gebucht" (booked), "abgesagt" (cancelled) or "verschoben" (moved).
* New: "Add to Outlook calendar" in the confirmation.
* The cancellation email to the client carries a calendar file that removes the appointment from the calendar again.
* New setting "Technical notices to": the address for messages about problems, for example when Brevo rejects a template.
* New tab "About & feedback" with links for ratings, the support forum and a feedback form. No notices on the dashboard and nothing in the frontend.
* The WordPress privacy tools now also delete a reminder that waits at Brevo.
* The database gets new columns for all this. If the update of the tables fails, a notice in the backend names the missing columns and the plugin tries again on the next page load.
* Uninstalling with "delete everything" also removes the settings of the Brevo templates, deletes reminders that still wait at Brevo and revokes the Google access. In a multisite network every site is cleaned up according to its own setting.
* The data export of the WordPress privacy tools contains the booking source, rescheduling and cancellation details.
* For developers: the new action ffbooking_booking_ready passes the booking as stored in the database. ffbooking_booking_created keeps passing the booking data as before.
* New: Setup by link. A web designer can send the customer up to three links instead of asking for credentials: link 1 connects Google Calendar, link 2 enters the Brevo API key, link 3 lets the customer decide which all-day entries prevent bookings. For each task you choose "I do it myself" or "Send by link". Mixing is fine. The setup status at the top of the settings shows the chosen way and the state of each link.
* Each link has its own "Addition to the instructions" for a personal note. The built-in instructions are always included. "View the instructions behind the link" shows the setup page as a preview with fields switched off.
* The customer opens the link without a WordPress account. The page guides through the steps, checks every entry with Google or Brevo straight away and shows every error in plain words. The Google project stays in the customer's own Google account.
* Links are valid for 24 hours, 3 days or 7 days, link 3 also 14 days. Only a hash of the link is stored. A link works for one task, ends when the task is done, can be revoked at any time and stops working when you do the task yourself in the backend.
* Protection: after ten wrong links from the same IP address the page pauses for an hour. After five rejected Brevo keys the link is locked and you get an email.
* Emails to the customer come from your website, replies go to the person who sent the link. You get an email for every finished link.
* Google: link 1 needs a second redirect URI in the customer's Google client. The setup assistant, the setup page and the email to you show it with a copy button.
* Brevo: the plugin recognises when Brevo blocks requests because of the "Authorised IPs" setting and explains what to change.
* The Google client secret and the Brevo API key no longer appear on the settings page or in its page source. The field stays empty and shows the last four characters of the saved value. Leave it empty to keep the value, type a new one to replace it, or tick "Delete the saved value".
* The client secret, the Brevo API key and the Google tokens are now stored encrypted. Existing values are encrypted automatically after the update. Nothing to do.
* Optional: define FFBOOKING_ENCRYPTION_KEY in wp-config.php to keep the key out of the database. FFBOOKING_GOOGLE_CLIENT_SECRET and FFBOOKING_BREVO_API_KEY replace the fields completely.
* Fixed: the booking form now also loads on websites with plain permalinks.
* The keys in the links for cancelling and rescheduling are removed from the address bar once the page has loaded. These pages are not cached and send no referrer.
* Booking form: better support for keyboard and screen readers (focus, announcements, required fields). A page that stayed open for hours books without a reload.
* A cancellation link no longer works for appointments in the past. Names that contain a web address are rejected.
* Brevo tab: if your Brevo account has no contact lists yet, the hint now says so instead of asking for the API key.
* If stored credentials can no longer be decrypted, for example after the key in wp-config.php changed, a notice names them and says what to do.
* Google Calendar: if an entry cannot be deleted or moved, the plugin retries deleting every hour and tells the address for technical notices when it needs your help. Each booking remembers its calendar, so cancelling and rescheduling still work after you choose another target calendar.
* Booking and rescheduling always check the current state of your Google calendar, so an entry you made a moment ago counts at once. Requests for free times that have to ask Google are limited to 120 per 10 minutes per visitor. Attempts to reschedule are limited to 20 per hour and booking.
* The placeholder {vorname} skips titles such as "Dr." and understands "Surname, First name". The cancellation email carries its calendar file even when the appointment type has been deleted.
* Booking form: arrows at the row of days. In the backend the lists of bookings and appointment types fold up on phones, and the setup status only shows "Setup by link" when you use it.

= 1.8.1 =
* All-day entries tab: the single switch is replaced by two default settings, "Recurring all-day entries prevent bookings" and "One-time all-day entries prevent bookings". Both are ticked by default, which is the behaviour before 1.8.0. Untick the first one so birthdays no longer prevent bookings. Sites that had switched on "Decide all-day entries individually" in 1.8.0 get the first box unticked automatically.
* Changing a single entry now works without any switch. The column is called "Prevent bookings?" with yes and no.
* Ticking or unticking a default setting now switches the matching entries in the list right away, before you save. Entries you changed individually stay as they are. A note below the box names them and offers to set them to the default setting as well.
* Changing a default setting no longer turns the entries shown on the page into individual choices. Only entries you actually change are stored.
* Clearer texts in the All-day entries tab and in the hint for private calendars.

= 1.8.0 =
* Logo: choose your logo from the media library under Settings, Design. It appears at the top of every email and, if you tick the box, above the booking calendar.
* The Design tab has a live preview of the booking calendar. Every colour and font change shows up straight away, before you save.
* Quick start for colours: enter your main colour and your page background, the plugin calculates all nine colours from them.
* Every colour field now says where the colour is used.
* Lines and frames in the booking calendar follow the text colour. Before, they were light grey and almost invisible on a white background.
* Text on the booking button and on the selected time switches to dark on light accent colours such as turquoise or yellow, in the calendar and in the emails.
* Brevo: Test connection now checks the contact fields in your Brevo account and creates missing ones as text. Accounts in English with FIRSTNAME and LASTNAME are detected and used for the name.
* The Brevo tab explains that the plugin sends confirmation, reminder and cancellation emails itself and that no form in Brevo is needed.
* The Google setup assistant explains that the logo under Branding only appears in Google's sign-in window.
* Choosing an appointment type on a phone now scrolls to the calendar. Before, it opened below the screen and the tap seemed to do nothing.
* The choice has a heading, "Choose your appointment type". The cards tell screen readers which one is selected.
* New shortcode attribute events="a,b": a page shows only these appointment types, in the order given.
* The interval field is now called "Start times every … min" and shows the resulting start times for a sample window from 9:00 to 12:00 while you type.
* New setting under Design: show times with their end, for example 11:00–11:45.
* New tab "All-day entries" (off by default). Google often reports all-day entries as busy, so a birthday blocked the whole day. When switched on, entries that repeat, such as birthdays, do not block, one-time entries such as holidays do, entries with a time always do. You can override this per entry, a choice for a series applies to all its dates. The list shows all all-day entries from today onwards with search by title, a filter for blocking or not blocking and 10, 20 or 50 entries per page. Only the entry ID and your choice are stored, Google Calendar stays unchanged.
* Calendars shared only as free/busy keep blocking on all-day entries. The tab names them.
* The Google tab explains how to add a private calendar from another Google account and has a button to reload the calendar list right away.

= 1.7.0 =
* If Google ends the calendar connection or no longer accepts the client, the plugin now emails the notification address once, shows a red notice on the plugin pages, the dashboard and the plugin list, and marks the connection as interrupted in the setup status and on the Google tab. A short outage at Google only triggers an email if it lasts more than six hours.
* One reminder email after three days if the connection is still interrupted, and an all-clear email once it works again. The all-clear only goes out if a warning email was sent before. Both can be switched off with the filters ffbooking_google_alert_reminder and ffbooking_google_alert_all_clear.
* The plugin checks the connection once an hour, so an ended connection is noticed even when nobody visits the booking page.

= 1.6.2 =
* Fix: the Reply-To name in emails to the site owner no longer arrives with escaped quotation marks.
* GitHub version only: a newer release is shown as an update even when the update check at WordPress.org fails.

= 1.6.1 =
* Emails look less like phishing to spam filters: links no longer show a web address as their text. The video call link in the new booking email reads "Open Google Meet", the footer links the site name instead of the host name. Mail services that rewrite links for click tracking no longer create a mismatch between link text and target.
* New booking and cancellation emails to the site owner have a Reply-To header with the person who booked, so replying goes straight to them.

= 1.6.0 =
* New option under Settings, Privacy: add the ad identifier from the link to the booking source. With it switched on, utm_source and utm_content from the address are appended, for example "Ad Meta / ad-03". A platform name that is already part of the source is not repeated. Only letters, digits and hyphens are stored, at most 40 characters per value. Off by default.
* The values are read in the browser, so booking pages can stay in the page cache. The browser keeps them in the open tab (sessionStorage, no cookie), so they also count when the booking happens on another page of the website.
* The suggested privacy policy text mentions the stored identifier when the option is on.

= 1.5.0 =
* New preview when editing an appointment type: the free times of the next 14 days, calculated from the values in the form before saving, with business hours, buffers, minimum notice, blocked days, Google Calendar and existing bookings.
* New button "View booking calendar": opens the booking calendar as visitors see it, also for appointment types that are not bookable yet. Only admins can open it and nothing can be booked there.
* New button "Copy business hours": fills the time windows of an appointment type with the business hours from the settings in one click.
* Clearer explanation of how business hours and the time windows of an appointment type work together.

= 1.4.2 =
* The settings page is split into tabs: Google Calendar, Times and limits, Emails, Brevo, Privacy, Design and Recent errors. The setup status stays on top. The page remembers the tab you used last.
* Links from the setup status open the right tab. If the browser rejects a field on saving, its tab opens so you can see why.

= 1.4.1 =
* New in the plugin list: links to the setup guide and to the support forum, and a donate link next to the settings.
* Self-hosted edition only: "Check for updates" in the plugin list. The edition in the WordPress plugin directory updates through wordpress.org.

= 1.4.0 =
* New: a step-by-step Google setup assistant on the settings page. It links to the right pages of the Google Cloud Console and has copy buttons for the values you need to enter.
* New: "Check with Google" tests the client ID, the client secret and the redirect URI before anyone signs in, and says what is wrong in plain words.
* New: "Check connection" tests the token, the Calendar API and the target calendar without changing anything.
* New: the client ID and secret are trimmed on saving, and the fields warn while you type when they are swapped or incomplete.
* New: if Google ends the connection, for example because the app is still in testing mode, or the client is deleted, the settings page and the setup status show the cause and the way out.
* If you untick the calendar permission on Google's consent screen, the plugin refuses the connection with a clear message instead of failing later.
* German translation updated.

= 1.3.2 =
* The plugin checks that its two database tables exist after creating them. Only then it stores the schema version.
* If a table is missing, the backend shows a notice with the table name and the message of the database. The plugin tries again on every page load and finishes the setup once the tables exist.
* Creating the tables prints nothing, also with WP_DEBUG, so activation never shows "unexpected output".
* Without its tables the plugin runs no queries: the booking form shows a short note, the REST routes and the reminder cron stay off.

= 1.3.1 =
* The plain-text version of the plugin's emails now reaches the recipient with mail plugins that talk to the provider directly, for example Fluent SMTP with Brevo. Before, those emails went out as HTML only, which spam filters score higher.
* Only emails sent by this plugin get the plain-text version. Emails from other plugins are left alone.
* Links appear with their address in the plain-text version, so the cancellation link is no longer missing there.
* The test email uses the same layout as the real emails and shows the sender address, so the spam check says more about real bookings.
* The plugin uses its own random secret for the form token and for the hashed IP address in the rate limit. It no longer reads the keys and salts of WordPress.
* Fonts and colours from the settings are checked before they reach a stylesheet or an email. A font list keeps only font names.
* Emails and the cancellation page pass their HTML through wp_kses() before it is output.

= 1.3.0 =
* Every name the plugin registers in WordPress now starts with ffbooking, as the plugin directory requires: database tables, options, hooks, REST namespace, shortcode, admin pages and asset handles. The update renames the tables and options by itself. Bookings, appointment types, settings and the Google connection stay as they are.
* Shortcode: `[ffbooking]` replaces `[ff_booking]`. Pages with the old name keep working.
* Cancellation links in emails sent before the update keep working.
* The redirect URI of the Google connection now ends in page=ffbooking-settings. The existing connection keeps working. Before you connect Google again, add the new address in the Google Cloud Console; a notice in the backend shows it.
* If the database tables cannot be renamed, the backend shows the database error. Nothing is deleted, and the plugin tries again on the next page load.
* The stand-alone cancellation page attaches its two style rules to the stylesheet instead of printing a style element.
* The plugin directory edition ships without translation files; translations come from translate.wordpress.org. The self-hosted edition keeps the German translation.

= 1.2.6 =
* Plugin URI now points to the development repository on GitHub, the author URI stays fines-finest.com. The plugin directory requires both to differ. No functional change.

= 1.2.5 =
* Buffers add up between two bookings: the buffer after the earlier appointment plus the buffer before the next one. Before, only the larger of the two counted. With the defaults (0 before, 15 after) nothing changes.
* Entries from Google Calendar keep the slot's own buffers around them: the buffer after in front of the entry, the buffer before behind it.
* New per appointment type: "Enter the buffers in Google Calendar as blocked time". Every booking then creates two extra entries, "Preparation" before and "Follow-up" after the appointment, marked as busy, without guests. They are deleted together with the appointment. If one of them cannot be created, the error log says so and the booking stays valid.
* The buffers are chosen from a list in 5-minute steps up to 120 minutes instead of typed.
* The double-booking check behind the booking lock respects the buffers of both sides.
* Database: two columns for the IDs of the blocked times and one for the new option. Existing data stays unchanged.

= 1.2.4 =
* Directory edition: the update texts of the self-hosted edition are no longer part of its code. No functional change.
* Changelog shortened to the 1.2 series. Older entries are listed in changelog.txt in the plugin folder.

= 1.2.3 =
* Self-hosted edition only: "Check for updates now" button in the settings, and "Check again" on the WordPress Updates page clears the plugin's update cache first. The edition in the WordPress plugin directory updates through wordpress.org and is not affected.

= 1.2.2 =
* Coffee fund: a link to say thank you to the developer, shown in the plugin directory and at the end of the settings page.
* Banner, icon and screenshots for the WordPress plugin directory.
* Settings and appointment types are linked from the plugin list.
* One click creates the booking page with the shortcode and saves its address, straight from the setup status.
* Copy button next to every shortcode.
* Resend the confirmation email with the calendar file from the bookings list.
* Duplicate an appointment type. The copy is inactive until you release it.
* If no privacy policy link is set, the consent checkbox links to the privacy policy page from Settings, Privacy.
* The day strip snaps into place when swiping on phones.

= 1.2.1 =
* The slot calculation steps through the wall-clock minutes of a day instead of PHP time intervals. In the repeated hour at the end of daylight saving time every time is offered exactly once, on every PHP version.
* Automated tests for the slot calculation (time windows, business hours, buffers, minimum notice, daily limit, blocked days, horizon, both daylight saving changes), the reminder window and the phone number normalisation. They run automatically for every commit and before every release.
* Cancellation links never dead-end. If the booking page is renamed or deleted, if none is set, or if the link matches no appointment, the plugin shows its own lean cancellation page with a clear message. On the booking page itself the cancellation stays in the design of your site.
* New in the setup status: a fifth row for the reminder task with last and next run. It warns when the task is not scheduled or more than an hour overdue, and explains the required server cron job when WP-Cron is disabled. A "Run now" button triggers the run by hand.
* Ready for the WordPress plugin directory: readme in English, Plugin Check without errors, setup guide moved to docs/INSTALL.md. Every release also builds a version without the self-hosted updater for the directory.

= 1.2.0 =
* The plugin is translatable. The source language is English, the German translation ships as a language pack, now with umlauts in all texts and emails.
* The text domain is fines-finest-booking instead of ff-booking, as required by the WordPress directory.
* Dates and times in emails and in the backend follow the language of the site.
* Block themes: the booking widget did not receive its configuration because such themes render the content before the head section. Scripts are now registered early.
* The success message after booking showed "Uhr" twice.
* The notice after activation wrongly said that nothing could be booked without Google.
* The stored default consent text without umlauts is replaced once by the new version. Custom wording stays untouched.

Older versions are listed in changelog.txt in the plugin folder.

== Upgrade Notice ==

= 1.10.0 =
Requests, appointments entered by you and an email after the appointment are new and off until you use them. Before going back to 1.9.x, confirm or decline all open requests. Clear the page cache after the update.

= 1.9.1 =
Old short names of renamed appointment types keep working. New optional settings for a public contact address and a separate sender for notifications.

= 1.9.0 =
Rescheduling is on for all appointment types after the update. Switch it off per appointment type if you do not want it. Credentials and Google tokens are stored encrypted from now on: going back to 1.8.1 means entering them again and reconnecting Google.
