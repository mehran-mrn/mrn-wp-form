=== MRN Forms ===
Contributors: mrnwp
Tags: form builder, contact form, conditional logic, email notifications, rtl
Requires at least: 6.6
Tested up to: 7.2
Requires PHP: 8.1
Stable tag: 1.19.3
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

A lightweight bilingual form builder with drag and drop, conditional logic, entries, file uploads, and email notifications.

== Description ==

MRN Forms lets you build and style WordPress forms without a page builder. It includes a visual editor, an entry inbox, configurable email notifications, and Persian/English interfaces with automatic RTL/LTR layouts.

[Product website](https://mrnwp.ir/mrnforms) | [MRNWP](https://mrnwp.ir) | [Source and issue tracker](https://github.com/mehran-mrn/mrn-wp-form)

= Features =

* Drag-and-drop form builder with live preview and fifteen field types.
* Field types include short text, email, phone, number, long text, select, radio, checkbox, date, file, consent, hidden, heading, HTML, and service location.
* Conditional visibility and fields required when another field is empty.
* Client and server validation, honeypot protection, form nonces, and rate limits.
* Configurable field widths, labels, colors, spacing, and custom CSS classes.
* Entry inbox, read/spam statuses, and CSV exports.
* Administrator notifications and respondent receipts with responsive HTML templates, brand colors, logos, and merge tags.
* Conditional notification recipients.
* Shortcodes, a dynamic Gutenberg block, and a theme function.
* JavaScript submission with a standard POST fallback for regular forms.
* Optional custom registration and SMS verification with [Anar Toolkit](https://wordpress.org/plugins/anar-toolkit/) 1.5.0 or later.
* Optional traffic attribution and events for an existing Google Analytics installation. Both are off by default.
* Optional Service location field with address search, pickup pins, editable coverage, and approved meeting points.
* Automatic RTL/LTR layouts and basic accessibility support.
* Uploads with configurable file type and size limits.
* No paid license, external account, or external runtime library is required for the form builder.

MRN Forms is developed by [Mehran Marandi](https://mehranmarandi.ir) as a product of MRNWP.

= Registration and SMS verification with Anar =

In Appearance and behavior > Anar and MRN Forms, select a required phone field with no visibility condition. Choose SMS verification before submission for regular forms. For registration, select Anar registration, publish the form, and select it under Anar > Settings > General. Both modes use Anar’s verification service and require JavaScript.

== Installation ==

1. Upload the plugin ZIP through Plugins > Add New > Upload Plugin, or copy the `mrn-forms` folder into `/wp-content/plugins/`.
2. Activate MRN Forms.
3. Open Forms > New Form, add fields, and publish the form.
4. Add the MRN Forms block to a page, or use `[mrn_form id="1"]` with your form ID.

== Display without a page builder ==

= Shortcode =

`[mrn_form id="1"]`

Or use a form slug

`[mrn_form slug="contact-us"]`

= Theme template =

`<?php mrn_form( 1 ); ?>`

Or pass display options

`<?php mrn_form( 'contact-us', array( 'showTitle' => false ) ); ?>`

= Gutenberg =

Add the MRN Forms block and select a published form.

== Merge Tags ==

* `{form_title}` — Form title
* `{form_id}` — Form ID
* `{entry_id}` — Entry ID
* `{site_name}` — Site name
* `{site_url}` — Site URL
* `{admin_email}` — Default administrator email address
* `{all_fields}` — Table of all responses
* `{field:email}` — Value of the field with the key `email`

Separate multiple email recipients with a comma or a `;`.

== Theme customization ==

Each form has its own appearance settings. You can override these CSS variables on `.mrnf-shell` for finer control.

`--mrnf-primary`, `--mrnf-accent`, `--mrnf-bg`, `--mrnf-text`, `--mrnf-gap`, `--mrnf-radius`

For example

`.my-form { --mrnf-primary: #222; --mrnf-radius: 4px; }`

Add the `my-form` class under Appearance and behavior > Custom CSS class.

== Developer API ==

The main filters and actions are listed below.

* `mrnf_submission_values` — Filter validated values before saving
* `mrnf_after_entry_created` — Runs after an entry is saved
* `mrnf_after_submission` — Runs after notification delivery is attempted
* `mrnf_after_notification` — Runs after each notification is sent
* `mrnf_notification_results` — Filter the results from notification channels
* `mrnf_rendered_form` — Filter the final form HTML

== Privacy ==

When Anar verification is enabled for a form, Anar sends the mobile number and verification message to the SMS provider configured by the site administrator. Custom field answers are stored according to the form settings and registration answers are saved in the form inbox.

Form definitions, submitted values, and delivery logs are stored in this site's database. Entry metadata includes submission time, the logged-in user ID when present, browser user agent, referring URL, and a keyed one-way IP hash. Raw IP addresses are not saved with entries; the hash is used for abuse control. Notifications use WordPress `wp_mail()` and the site's configured mail transport, and are sent to configured recipients. The plugin does not send entries or usage statistics to MRNWP or the developer.

Traffic attribution and analytics events are separate opt-in settings under Forms > Settings, and are off by default. Configure privacy notices and any required visitor consent before enabling them.

When attribution is enabled, source, medium, campaign, term, content, landing page, referrer, and capture time are saved in browser session storage and with submissions on this site. Attribution page URLs omit query strings and fragments. These are browser-supplied reporting values, not trusted identity information.

When analytics events are enabled and the site already provides a `gtag` function, phone-click, WhatsApp-click, and successful-submission events are passed to that function. Events include the interaction type, page URL without query parameters, form ID for a submission, and traffic source/medium when attribution is enabled. Form answers, phone numbers, email addresses, and clicked-link text are not included. The site's existing analytics configuration controls script loading, delivery and consent, and Google may collect additional information under that configuration.

Optional service: [Google Analytics](https://marketingplatform.google.com/about/analytics/), [Terms](https://marketingplatform.google.com/about/analytics/terms/us/), [Privacy policy](https://policies.google.com/privacy).

The optional Service location field loads Google Maps Platform when someone opens the map or searches for an address. The browser requests the map from Google and sends the address query when the user clicks Find address. The site validates the pin against its own service areas and can store the confirmed address or meeting point and coordinates with the entry. [Google Maps Platform terms](https://cloud.google.com/maps-platform/terms) and [Google privacy policy](https://policies.google.com/privacy).

== Frequently Asked Questions ==

= Does it support Persian and English? =

Yes. The plugin includes both interfaces and follows the WordPress locale for RTL/LTR layouts. Other languages can use WordPress translations.

= Will the rename change my existing forms? =

Database tables, settings keys, shortcodes, REST routes, and the block name are retained. If you previously installed the development plugin in a `mrn-form` folder, deactivate that copy before activating the new `mrn-forms` package. Do not uninstall the old copy with its delete-data option enabled when you want to keep your forms.

= How are uploads stored? =

Allowed files are stored through the WordPress upload system and registered as private attachments. A private attachment does not make its underlying file URL private: anyone who knows that URL may be able to access it. Avoid collecting confidential documents unless your site also protects uploaded files.

= What happens when I uninstall the plugin? =

Data is retained by default. Enable the delete-data setting before uninstalling only when you want to permanently remove forms, entries, email logs, and settings. Media attachments and uploaded files are not removed by that setting.

= Where is the source code? =

PHP, JavaScript, and CSS sources are included in the plugin. No build step is required. The development repository is linked above. Code and artwork are distributed under GPLv2 or later.

== Optional Google Calendar booking ==

Drag a Google Calendar field to the desired position, then paste a public appointment schedule URL in the field inspector. Repeat for additional schedules. Saving a short link sends that link to Google to obtain the schedule address. Opening the calendar loads Google Calendar in the visitor's browser. In public link mode Google handles booking separately and the form does not send guest details to Google.

For integrated appointments, enable Google Calendar API and configure a web OAuth client under Forms > Appointment schedules. Use the exact redirect URI shown there. Save one profile per owned calendar and schedule, send the private authorization link to its owner, then enable bookings. Use a named IANA time zone. Configure weekdays, local hours, minutes per meeting, buffers, advance notice, booking window and closed dates. Select the profile on one Calendar field per stored form, map an email and optional name and phone fields, and choose whether a time is required. Clear any old schedule instructions. Disable external booking pages separately if all bookings must require the form.

Google receives OAuth credentials and account identity for authorization, calendar ID and date ranges for free/busy checks, and guest email, optional name, event title and times for calendar invitations after entry storage. Phone numbers remain in the form. Calendar tokens are encrypted using WordPress salts. Requires OpenSSL. Exclude booking pages from full-page caching. Appointments use the selected calendar only. Use Inbox to move or cancel a confirmed booking. Changes made directly in Google are not synced back. Check Google before retrying uncertain requests. Deleting a form or entry does not cancel Google events. Disconnect locally and revoke access in Google to remove permissions. [Terms](https://policies.google.com/terms) and [Privacy](https://policies.google.com/privacy).

== Screenshots ==

1. Visual form builder with live preview and configurable fields.
2. Entry inbox with traffic source, status, and export controls.
3. Email settings and optional attribution and analytics controls.

== Optional MRNWP support service ==

Administrators can submit tickets without an email code. Submission sends the administrator name, email, site URL, product, subject and message to [MRNWP](https://mrnwp.ir/support/). Conversations and private ticket keys are stored in the site database and shared by site administrators. Opening or replying to a ticket contacts MRNWP only for that conversation. The list and search are local. Notice checks send the product identifier and automatic checks are opt-in. MRNWP receives the server IP. This service is optional. [Privacy](https://mrnwp.ir/privacy/)

== Optional Dropbox integration ==

For a shared destination, paste your existing Dropbox File Request URL into the form Notifications panel. No connection or API credentials are needed. All submissions use the same upload-only link. Matching depends on customers including the reference in their filenames. Manage the URL and deadline in Dropbox.

Each site administrator can register a scoped Dropbox App Folder app, allow public clients, enable file_requests.write and connect with its own App Key in Forms > Settings. Authorization uses Dropbox OAuth with PKCE and an encrypted refresh token. No app secret or MRN relay is required. Enable file requests separately per form in Notifications. Choose a required email field and a trusted manager. These two emails are independent of existing notifications. Disable overlapping notifications as needed.

In automatic mode the site sends a random reference, destination folder, year and optional deadline to Dropbox on submission. Dropbox receives uploaded documents directly. The integration does not send responses or email addresses to the Dropbox API. Do not collect the same documents through a regular file field. Anyone with the emailed link can submit files until the request closes. Deadlines require a compatible plan. Zero means no deadline. Closing requests and deleting documents are separate actions in Dropbox, including after disconnect or uninstall. Review mail logging and update your privacy notice before use. [Terms](https://www.dropbox.com/terms) and [Privacy](https://www.dropbox.com/privacy).

== Changelog ==

= 1.19.3 =
* Include the appointment time, time zone and Google Calendar confirmation status in notification emails.

= 1.19.2 =
* Choose an available day and time in the schedule time zone, with a native fallback.

= 1.19.0 =
* Add optional entry-based scheduling, calendar profiles, Google invitations and inbox controls for rescheduling and cancellation. Existing public booking links continue to work.

= 1.18.1 =
* Show the same shared Dropbox filename prefix and example in customer invitations and administrator emails.

= 1.18.0 =
* Edit equivalent admin alerts as one comma-separated recipient list. Skip blank recipients, deduplicate addresses and send privately.

= 1.17.0 =
* Stored entries now use background email jobs with per-recipient status and two automatic retries after reported failures. Forms without entry storage still send synchronously.
* Keep WP-Cron running for recovery if loopback requests fail. Interrupted attempts require manual review before resending.

= 1.16.1 =
* Persistent inline submission confirmations, keyboard focus and fallback text.

= 1.16.0 =
* Inbox notification counts, per-recipient history, targeted retries and Email Delivery Hub links. Older logs remain read-only.

= 1.15.0 =
* Style each calendar button independently with Outline (default), Filled, Soft or Link. Use the form primary color or choose a custom color.

= 1.14.0 =
* Position multiple independent Google Calendar fields in the form grid. Existing schedules become movable fields.
* Match the dialog header and mobile sheet to the form colors.

= 1.13.0 =
* Add a Google Calendar appointment schedule to individual forms with a desktop dialog and mobile bottom sheet.

= 1.12.1 =
* Show address suggestions while typing, support site-specific address directories and simplify map controls on mobile.

= 1.12.0 =
* Added a multi-select dialog style with visible selected options and an Apply selection button.
* Opened the coverage map in a larger dialog for drawing service areas, drawing exclusions, and placing meeting points.

= 1.11.1 =
* Moved the browser key to a dedicated Google Maps section in Settings and added a link to Google's setup instructions.

= 1.11.0 =
* Added a Service location field with editable coverage, exclusions, approved meeting points, and server-side validation.

= 1.10.0 =
* Optional per-site Dropbox connection and per-form file requests with separate customer and manager emails.

= 1.9.0 =
* Select fields now offer an optional selection dialog that opens as a bottom sheet on mobile. Standard dropdowns remain the default.

= 1.8.0 =
* Submit tickets without email verification, search local conversations and refresh individual threads. Removed software version reporting.

= 1.7.0 =
* Redesigned support inbox with search, filters and unread replies.

= 1.6.0 =
* Added optional private tickets and product notices.

= 1.5.1 =
* Use English source strings and bundle the Persian translation for the WordPress locale.

= 1.5.0 =
* Build custom registration forms for Anar with a required mobile field and save the answers in the form inbox.
* Verify mobile numbers by SMS before submission using Anar’s configured verification service.
* Add a bilingual integration card and a mobile-friendly verification step.

= 1.4.3 =
* Correct the WordPress.org contributor username to mrnwp.
* Use WordPress's default bottom placement for the top-level Forms menu.

= 1.4.2 =
* Prevent spreadsheet formula injection in CSV exports, including submitted answers and attribution fields.
* Keep database error details out of public submission responses.
* Include the complete GPL version 2 license text with the installation package.

= 1.4.1 =
* Add the `mrnf_submission_response` filter so an integration can send one submission to its own next step, such as payment.
* Add the `mrnf_entry_detail_aside` action for integration panels on the entry screen.

= 1.4.0 =
* Update the plugin name to MRN Forms and add the product logo.
* Add product, MRNWP, and developer links.
* Match the translation domain and release folder to mrn-forms while retaining stored forms and public APIs.
* Make attribution and existing-GA analytics events opt-in and off by default.
* Exclude contact numbers and link text from analytics events.
* Improve directory documentation and prepare a clean installation package.
* Fix fresh submission nonces when WordPress uses plain permalinks.

= 1.3.0 =
* Capture first-touch source, medium, campaign, landing page, and external referrer with each new entry.
* Show attribution in the inbox, entry details, and CSV exports.
* Send GA4 events for phone clicks, WhatsApp clicks, and successful MRN Forms submissions.

= 1.2.0 =
* Add a requirement-mode control to the form builder: optional, always required, or required when another field is empty.
* Add an alternative-field selector with safe reference cleanup when fields are renamed or deleted.
* Show conditional required indicators dynamically on frontend forms.

= 1.1.2 =
* Add cross-field required-without validation for text and upload alternatives.
* Display successful frontend submissions as accessible, dismissible toast notifications.

= 1.1.1 =

* Preserve a form's stable slug when editing fields, appearance, or notification settings.
* Keep all plugin administration screens inside the standard WordPress content area.

= 1.1.0 =

* Add the English interface for administration, the form builder, public forms, validation, and emails.
* Add automatic LTR layouts alongside RTL support.
* Credit Mehran Marandi and mehranmarandi.ir as the plugin developer.

= 1.0.2 =

* Fetch a fresh, uncached nonce before submission to prevent session errors on cached pages.

= 1.0.1 =

* Fix sidebar spacing and horizontal scrolling in the admin area for RTL and LTR layouts.

= 1.0.0 =

* Initial release with form building, entry management, email notifications, conditional logic, and developer tools.

== Upgrade Notice ==

= 1.4.0 =
Attribution and analytics events are now off by default. Enable the features you need under Forms > Settings after configuring privacy notices and consent.
