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
* Before you go back to 1.9.x, confirm or decline all open requests. The older version treats their time as free.
* Clear the page cache after the update and after you switch "Confirm bookings first" on or off.
* New: bookings as requests, per appointment type. The time is held until you confirm or decline by email or in the booking list. Calendar entry, Meet link, reminder and Brevo contact only follow after your confirmation.
* A request expires after 72 hours (adjustable) and at the latest 12 hours before the appointment. If it is less than 24 hours away, you have half of the remaining time. At most three open requests per email address.
* Five new emails around requests. "New request" contains the link to decide and never carries the person's address as the reply address. If it cannot be sent to you, the admin area tells you.
* Appointments of a type with requests cannot be moved by the person, only cancelled.
* New: "Add appointment" above the booking list, with free times, warnings and an internal note. You choose whether the person gets the confirmation and becomes a Brevo contact.
* New: an email after the appointment, off by default. You can switch it off for single appointments.
* New: history per booking. Bookings made before 1.10 only show what is known.
* New: with your own sender address for notifications, the emails to you have a button "Reply" that writes to the person, and no reply address of the person in the header.
* The confirmation has links for Google, Apple, Outlook.com and Microsoft 365 calendars. Clients with a Gmail address who are already a guest of the Google entry do not get the Google link.
* New placeholders {google_link}, {apple_link} and {microsoft365_link}, also for Brevo templates.
* New: the logo in the emails can be at the bottom. It links to your website.
* The booking list has more room for name and email address and works better on phones.
* The data export and the suggested privacy policy text cover the new data.
* For developers: ffbooking_request_rate_limit and ffbooking_ics_rate_limit limit wrong keys only, ffbooking_hold_margin_hours changes the 12 hours.
* The update adds database columns and a table. Existing bookings stay as they are.

= 1.9.1 =
* New: when you change the short name (slug) of an appointment type, the old short name keeps working in shortcodes and booking links. After saving, a notice lists the published pages (up to 10) that still use an old short name, including pages built with Oxygen, and shows the new shortcode.
* New: setting "Public contact address". Visitors see this address on the booking page, in the note for browsers without JavaScript and in error messages. With a public contact address set, your notification address no longer appears in the page source. Empty keeps the previous behaviour.
* New: optional sender address and name for the emails to you (new booking, rescheduled, cancellation, Google connection alerts, technical notices). With an SMTP plugin that has its own connection for this address, these emails go out without the tracking of your newsletter service. If sending with this address fails, the plugin tries once more with the normal sender. Emails to clients are unchanged.
* Cleanup: the update removes leftover scheduled tasks from versions before 1.3.0.

Older versions are listed in changelog.txt in the plugin folder.

== Upgrade Notice ==

= 1.10.0 =
Requests, appointments entered by you and an email after the appointment are new and off until you use them. Before going back to 1.9.x, confirm or decline all open requests. Clear the page cache after the update.

= 1.9.1 =
Old short names of renamed appointment types keep working. New optional settings for a public contact address and a separate sender for notifications.

= 1.9.0 =
Rescheduling is on for all appointment types after the update. Switch it off per appointment type if you do not want it. Credentials and Google tokens are stored encrypted from now on: going back to 1.8.1 means entering them again and reconnecting Google.
