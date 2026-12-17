# Design: Masteriyo LMS to Tutor LMS Migration

## Context

See `proposal.md` for why, and the four specs for the required behavior. All rules in `.claude/rules/data-migration.md` apply; this document records only the Masteriyo-specific decisions.

Analyzed: Masteriyo 3.5.2 (free) on the local site, plus Masteriyo's own Tutor → Masteriyo migrator (`addons/migration-tool/LMS/TutorLMS.php`), which documents the reverse field mapping. The scope is Masteriyo free and the add-ons it ships (every one has `Plan: Free` in its header). Masteriyo Pro features are out of scope: core keeps hooks and constants for them (`masteriyo_question_types` filter, `masteriyo_order_has_recurring_courses()` answering false without Pro, `PostType::COUPON`, `SUBSCRIPTION`), but the free plugin creates no such data.

### Where Masteriyo stores its data

| Data | Storage | Notes |
|---|---|---|
| Course | `mto-course` post + meta: `_regular_price`, `_sale_price`, `_price`, `_date_on_sale_from/to`, `_access_mode` (`open`, `need_registration`, `one_time`, `close`; `recurring` only works with Pro), `_duration` (minutes), `_highlights` (HTML list), `_featured_video_source/_url`, `_enrollment_limit`, `_enrollment_expiration_enabled/_duration`, `_enrollment_opens_on/_closes_on`, `_course_start_date`, `_end_date`, `_flow`, `_enable_course_retake`, `_wc_product_id`, `_masteriyo_is_sample_content` | Price type is derived from access mode |
| Taxonomies | `course_cat`, `course_tag`, `course_difficulty` (`beginner`, `intermediate`, `expert` + custom), `course_visibility` | `_category_ids`, `_tag_ids`, `_difficulty_id` mirror the terms |
| Section | `mto-section` post, `post_parent` = course, `menu_order` | |
| Lesson | `mto-lesson` post, `post_parent` = section, `menu_order`; meta `_video_source` (`self-hosted`, `youtube`, `vimeo`, `external`, `embed-video`, `live-stream`, `bunny-net`), `_video_source_url` (attachment ID when self-hosted), `_video_playback_time`, `_enable_preview`, `_download_materials`, `_pdf`, `_audio_source*`, `_lesson_type` | Lessons and quizzes share a section's ordering |
| Quiz | `mto-quiz` post, `post_parent` = section; `_pass_mark`, `_pass_mark_type` (`point`/`percentage`), `_full_mark`, `_duration` (minutes), `_attempts_allowed` (0 = unlimited), `_randomize`, `_reveal_mode`, `_questions_display_per_page`, `_show_details` | |
| Question | `mto-question` post: `post_title` = question, `post_excerpt` = description, `post_content` = JSON answers; meta `_type`, `_points`, `_answer_required`, `_randomize`, `_answer_explanation`, `_positive_feedback`, `_negative_feedback`, `_feedback` | Linked to a quiz by `post_parent` **or** `masteriyo_quiz_question_rel` (question bank, many quizzes, own `menu_order`) |
| Answers JSON | choice types: `[{name, correct}]`; sortable: `[{name}]` in correct order; matching: `[{prompt, match}]` or `{type: ImageToImage, imagePrompt, imageMatch}`; text-answer: none; fill-in-the-blanks, audio, video: Pro only | Graded by comparing answer **text** |
| Enrollment | `masteriyo_user_items` (`item_type = user_course`, `status` `active`/`inactive`, `date_start`, `date_end` in UTC) + itemmeta `_order_id`, `_price`, `_price_type`, `_group_id`, `_source`, `_revoked_by` | `user_id` is `CHAR(32)`: guest session keys possible |
| Progress | `masteriyo_user_activities`: `course_progress` row per user and course (`started`/`progress`/`completed`, `completed_at`); `lesson`/`quiz` rows with `parent_id` = that progress row; activity meta `resume_time`, `watched_full` (video position) | Dates in UTC. Course retake deletes the user's earlier activities and attempts, so only the latest run exists |
| Quiz attempt | `masteriyo_quiz_attempts`: totals, `earned_marks`, `attempt_status` (`attempt_started`/`attempt_pending`/`attempt_ended`), times; `answers` serialized `[question_id => answered]` (old) or `[question_id => {answered, correct, points, is_reviewed, note}]` (new) | |
| Order | `mto-order` post (status `pending`, `on-hold`, `completed`, `cancelled`, `refunded`, `failed`, no prefix; no `processing` in this version) + meta `_total`, `_discount_total`, `_tax_total`, `_currency`, `_conversion_total`, `_base_currency`, `_customer_id`, `_payment_method(_title)`, `_transaction_id`, `_date_paid`, `_billing_*`; items in `masteriyo_order_items` (`course`, `tax`, `fee`; `coupon` lines only with Pro) with itemmeta `course_id`, `quantity`, `subtotal`, `total`; notes as order comments | Regular price is not stored on the order. Free refunds are whole-order (status `refunded`, e.g. PayPal IPN); `mto-order-refund` partial refunds are Pro |
| Earning | `mto-earning` post (revenue-sharing add-on), status = order status, meta `_user_id` (course author), `_course_id`, `_order_id`, `_grand_total_amount`, `_total_amount`, `_instructor_rate/_amount`, `_admin_rate/_amount`, `_commission_type`, `_deductible_fee_name/_type/_amount` | Created on `masteriyo_new_order` for the **first** course item only; status follows `masteriyo_order_status_changed` |
| Withdrawal | `mto-withdraw` post (status `pending`/`approved`/`rejected`), meta `_withdraw_amount`, `_withdraw_method` (free-form), `_rejection_detail`; user meta `_withdraw_method_preference` | Add-on setting `withdraw.maturity_period` (default 7 days) has no Tutor equivalent |
| Wishlist | `mto-wishlist-item` post (add-on), `post_author` = user, `post_parent` = course | |
| Group | `mto-group` post (add-on), meta `_emails`, `_group_seats`, `_group_tier_id`; course meta `_group_courses_group_price`; user meta `masteriyo_group_ids` | Seat-based team purchase of one course; no Tutor equivalent |
| Review | comment `mto_course_review`, rating in `comment_karma`, title in `_title` meta, replies via `comment_parent` | |
| Q&A | comment `mto_course_qa`, threads via `comment_parent` | |
| Announcement | `mto-announcement` post (add-on) | |
| Roles | `masteriyo_instructor` (user meta `_approved`, `_instructor_apply_status`), `masteriyo_student`, `masteriyo_manager` | Tutor has no manager role |
| User profile | user meta `_profile_image_id`, `_public_profile_biographical_info`, `_public_profile_facebook_url`, `_public_profile_website_url`, `_public_profile_*` (phone, city, country…), `_billing_*` (first/last name, company, email, phone, city, postcode, country, state) | |
| Content markup | block `masteriyo/login-link`; shortcodes from `includes/Shortcodes/` (`[masteriyo_courses]`, `[masteriyo_account]`, `[masteriyo_checkout]`…) | Render as raw text once Masteriyo is off |

On this site: 1 draft sample course, 5 sections, 14 lessons, 2 quizzes, 15 multiple-choice questions; no enrollments, progress, attempts or orders. Test data must therefore be seeded (see Migration Plan).

## Goals / Non-Goals

**Goals:**
- Convert content in place so post IDs (and every Masteriyo reference to them) stay valid.
- Keep every Masteriyo table, comment, order and refund untouched; record migration state on the Tutor side.
- Reuse the plugin's factories, hooks, `ErrorHandler`, batching shape and the shared order-price helper.

**Non-Goals:**
- Every Masteriyo Pro feature: coupons, partial refunds, recurring courses and subscriptions, course bundles, assignments, fill-in-the-blanks/audio/video questions, date or days content drip, additional course instructors, Zoom. Found data is counted in the report only.
- Free data Tutor cannot represent: image-to-image matching questions, groups and seats, SCORM packages, Google Meet and live-stream sessions, lesson/quiz reviews, review replies, guest records, video resume positions, quiz grading policy, cohort mode and course start/end dates, certificate templates (Tutor Pro re-issues certificates from completion once a template is set), earnings maturity period, withdrawal rejection reasons, display and integration settings, notifications, carts, sessions and webhooks. Each is reported when found.
- Migrating Masteriyo native orders into WooCommerce orders.

## Decisions

### D1. Convert posts in place; questions become table rows
Course, section, lesson and quiz posts change type in place (`mto-course` → `courses`, `mto-section` → `topics`, `mto-lesson` → `lesson`, `mto-quiz` → `tutor_quiz`) with `$wpdb->update` + `clean_post_cache()`, keeping status, author, dates, parent and `menu_order`. Because sections are already posts parented to the course and items are already parented to sections, no new topic posts are created and the mixed lesson/quiz order is preserved for free. Each lesson also gets `_tutor_course_id_for_lesson` = course ID, as the Sensei flow writes, because Tutor looks a lesson's course up by that meta rather than by the parent chain.
`mto-question` posts stay as they are; their content is copied into `tutor_quiz_questions` / `tutor_quiz_question_answers`.
*Alternative:* clone posts, as Masteriyo's own migrator does. Rejected: the rules require in-place conversion, and cloning would leave Masteriyo and Tutor showing the same course twice.

### D2. A plugin-owned map table instead of markers on Masteriyo rows
A new table `{prefix}tlmt_migration_map` (`lms`, `entity`, `source_id`, `source_key`, `target_id`, `status`, `note`, `created_at`, unique on `lms + entity + source_id + source_key`) records every migrated or skipped Masteriyo record: course, question per quiz, answer per question, enrollment row, progress row, attempt, order, review, Q&A comment, announcement. Pending queries are `NOT EXISTS` against it, so no step needs an offset and nothing is written into Masteriyo's tables. The table is created on first use with `dbDelta` and is generic so future migrations can use it.
*Alternatives:* marker meta on Masteriyo posts and `masteriyo_user_itemmeta` (writes into the source), or options via `MigrationMapper` (one serialized option grows with every attempt and answer). Rejected.

### D3. Course step order and failure handling
Per course, inside one `try/catch`:
1. Instructors: course author (and pending Masteriyo instructor applications) become Tutor instructors and are linked once.
2. Taxonomies, course meta, pricing and product (`ProductFactory`), announcements.
3. Questions for each quiz (skipped when the map already has the quiz's questions), then quiz options.
4. Sections, lessons, quizzes converted in place.
5. Course converted in place last; map row `course` written.
Steps 1–4 are idempotent, so a failed course stays `mto-course`, gets a `failed` map row with the reason, is excluded from the rest of the run, and is retried on the next run (the first batch of a run clears `failed` rows).

### D4. Question and answer mapping
| Masteriyo | Tutor | Notes |
|---|---|---|
| `true-false` | `true_false` | |
| `single-choice` | `single_choice` | |
| `multiple-choice` | `multiple_choice` | `has_multiple_correct_answer = '1'` |
| `sortable` | `ordering` | answer order = correct order |
| `matching` (text) | `matching` | prompt → answer title, match → `answer_two_gap_match` |
| `matching` ImageToImage | skipped, reported | Tutor image matching pairs an image with text |
| `text-answer` | `open_ended` | manual grading |
| `fill-in-the-blanks`, `audio`, `video` | skipped, counted as Pro data | Pro types; the free plugin binds no model for them |

Points → `question_mark`; `post_excerpt` → description; `_answer_explanation` plus positive/negative feedback → `answer_explanation`; `_answer_required` → `answer_required`; settings stored as `'1'`/`'0'` strings. Shared bank questions are inserted once per quiz using that quiz's `menu_order` from `masteriyo_quiz_question_rel`. Each Tutor answer ID is mapped by (question, answer index) and the answer text is kept for attempt matching.

### D5. Course settings and pricing
- Duration minutes → `_course_duration` `{hours, minutes, seconds}`; difficulty slug → `_tutor_course_level` (`beginner`, `intermediate`, `expert`; anything else → `all_levels` + report); `_highlights` list items → `_tutor_course_benefits` lines; featured video → course `_video` by source.
- `_tutor_course_settings`: `maximum_students` ← `_enrollment_limit`; `enrollment_expiry` ← expiration duration when enabled; `course_enrollment_period = yes` with `enrollment_starts_at`/`enrollment_ends_at` ← `_enrollment_opens_on`/`_closes_on`.
- Access mode: `open` → free + `_tutor_is_public_course = yes`; `need_registration` → free; `one_time` → paid with regular price, plus sale price only if the sale window is open at migration time (otherwise reported); `recurring` (left from a former Pro install) → paid one-time at the regular price + report; `close` → enrollment period ending at the migration date, so existing students keep access and nobody new can enroll.
- `_flow = sequential` → Tutor Pro content drip "unlock in sequence" when the add-on is active; otherwise free navigation + report.
- `featured` term in `course_visibility` → `_tutor_is_featured = 1`.
- Under WooCommerce monetization, `_wc_product_id` becomes `_tutor_course_product_id` and the product gets `_tutor_product = yes`; no product is created when one exists.

### D6. Lessons
Video by `_video_source`: `self-hosted` → `html5` with `source_video_id` = attachment ID; `youtube`, `vimeo` → same; `external` → `external_url`; `embed-video` → `embedded`; `bunny-net` → Tutor's `bunnynet` source when the Tutor Bunny.net integration is active, otherwise no video + report; `live-stream` and Google Meet lessons → no video + report. `_video_playback_time` → runtime. `_video` is written only when a source URL exists. `_enable_preview` → `_is_preview`. `_download_materials`, `_pdf` and uploaded audio attachment IDs → `_tutor_attachments`. `[h5p id=…]` shortcodes stay in the content (they render while the H5P plugin is active; Masteriyo's H5P results are not migrated). SCORM lessons (`_scorm_package`) keep their text and are reported.

Content clean-up (course, lesson and quiz content, after video and attachments are extracted): remove `<!-- wp:masteriyo/... -->` blocks and shortcodes whose tag starts with `masteriyo_` with `strip_shortcodes()` limited to those tags; keep `[h5p]` and every other plugin's markup; report each post and the removed tags.

### D7. Learner data
- Enrollments: pending query on `masteriyo_user_items` rows of type `user_course` whose course is migrated and whose `user_id` is numeric. `date_start` (UTC) → `post_date_gmt`, site time → `post_date`; `active` → `completed`, `inactive` → `cancelled`; a `date_end` in the past → `cancelled` and reported as expired. `_is_tutor_student` = Unix time of the earliest enrollment. Users with only the `masteriyo_student` role and no enrollment get `_is_tutor_student` with their registration time.
- Each enrollment gets `_tutor_enrolled_by` (the Sensei flow's meta): `order` when `_order_id` is set, otherwise `admin` when `_source` says an administrator enrolled the user, else `self`. The orders step writes `EnrollmentModel::ENROLLMENT_ORDER_ID_META` (`_tutor_enrolled_by_order_id`) with the Tutor order ID.
- Enrollment `_order_id` is kept in the map so the orders step links the Tutor enrollment to the Tutor order. `_group_id` enrollments migrate like any other; the group is reported.
- Progress: completed `lesson` rows → `_tutor_completed_lesson_id_{id}` = completion Unix time; a completed `course_progress` row → `course_completed` comment dated `completed_at` in site time. `quiz` activity rows are not written (Tutor derives quiz completion from attempts); `resume_time`/`watched_full` are dropped.
- Attempts: `attempt_ended` and `attempt_pending` rows only. Answers are read in both formats; for each question of the quiz the student's `answered` text is matched to the mapped Tutor answers (sortable and matching by order/pairs, choice types by name). Missing questions get an incorrect row with 0 points. Unreviewed text answers → `is_correct = NULL`, attempt status `review_required`; reviewed ones keep `points`; `note` → `attempt_info['question_feedback']` keyed by the Tutor attempt answer ID. Totals, earned marks and times come from the attempt row; old-format attempts are re-graded from the stored answer text. Pass/fail = earned marks against the quiz's pass mark.
- Wishlists: `mto-wishlist-item` of a numeric user on a migrated course → `_tutor_course_wishlist` user meta, skipped when that row already exists.
- Guest rows (non-numeric `user_id`) are counted and reported, never migrated.

### D8. Orders, earnings and withdrawals
Orders only under Tutor native monetization; under WooCommerce monetization the step returns a message and migrates no native orders. Per order, through Tutor's order model with explicit data:
- Status table from the sales spec; `_date_paid`/`post_date_gmt` → order dates in UTC.
- Items: course lines only; prices from `SalesData\WooToNative\Helper::get_order_item_prices()` with the course's current regular price (never below the paid price), the line subtotal and the line total, so the sale discount matches the native checkout. `_discount_total` → discount; `_tax_total` → tax. Coupon lines (Pro) are counted in the report and not applied.
- Refunds: status `refunded` → `refund_amount` = total, `net_payment` = 0.
- Currency: if `_currency` differs from the base currency, use `_conversion_total` when present, else skip and report.
- Payment method through `Orders/PaymentMethodMapper` (as in Sensei): `paypal`, `stripe`, `mollie`, `lemon-squeezy` → their names, `offline` → Tutor's `manual`; unknown → `_payment_method_title`, else the key in title case.
- Billing, payment method, transaction ID, order notes and a source note as `history`, and `_tlmt_masteriyo_order_id` go into order meta. Paid/refunded orders link the buyer's enrollments; a missing enrollment is created only for a paid order.

**Earnings are copied, not recalculated.** Each `mto-earning` becomes one `tutor_earnings` row with the mapped Tutor order ID and the Tutor order status (from the same status mapper), `course_price_grand_total` ← `_grand_total_amount`, `course_price_total` ← `_total_amount`, instructor/admin amounts and rates, `commission_type`, `deduct_fees_*`, `process_by = 'Tutor'`, `created_at` ← the earning's date. Insertion goes through one small writer (`Earnings/EarningCopier`) that checks the map first. This is an explicit exception to rule §6 ("never insert `tutor_earnings` rows by hand"), because Tutor's `prepare_order_earnings()` recalculates with Tutor's current commission rate and would change every instructor's balance and conflict with withdrawals already paid. Consequences, accepted:
- Orders without an `mto-earning` (add-on never enabled, or the second and later courses of a multi-course order, which Masteriyo never credits) get no Tutor earning; counted in the report.
- Tutor's commission settings apply only to sales made after the migration.
*Alternative:* recalculate with `prepare_order_earnings()`. Rejected: it changes balances and invents instructor payouts on sites that never shared revenue.

**Withdrawals.** Each `mto-withdraw` → one `tutor_withdraws` row: `user_id`, `amount` ← `_withdraw_amount`, `status` (same three values), `created_at`/`updated_at` from the post dates, `method_data` serialized in Tutor's format (`withdraw_method_key`, `withdraw_method_name`, fields with `value`/`label`). Method mapped by name: PayPal → `paypal_withdraw` (email), bank → `bank_transfer_withdraw` (account fields), e-check → `echeck_withdraw`; unknown → key `masteriyo_{slug}` with only the name. Every value passes `sanitize_text_field()` (an existing row on the test site holds a file path in a PayPal email field). `_withdraw_method_preference` → the instructor's saved Tutor withdrawal method when it maps. `_rejection_detail` goes to the report. Withdrawals run after earnings so Tutor's balance (completed earnings − non-rejected withdrawals) equals Masteriyo's.

### D9a. Users: profiles, billing, managers
Runs with instructor conversion (instructors) and the enrollments step (students):
- `_profile_image_id` → `_tutor_profile_photo`; `_public_profile_biographical_info` → `_tutor_profile_bio`; `_public_profile_facebook_url` → `_tutor_profile_facebook`; `_public_profile_website_url` → `_tutor_profile_website`. Written only when the Tutor meta is empty; URLs through `esc_url_raw()`, text through `sanitize_textarea_field()`.
- `_billing_*` → one `tutor_customers` row per user (first/last name, email, phone, `billing_zip_code` ← postcode, city, state, country; company has no column), written by the Masteriyo `Orders\Customers` class (the WooCommerce → native `Customers` code reads WooCommerce customers, so it is not reused) and skipping users who already have a row. Runs in the orders step for every user with billing meta, buyer or not.
- `masteriyo_manager` users are listed in the report; no role is added or removed.

### D9. Reviews and Q&A
Reviews → `tutor_course_rating` comments with `tutor_rating` = `comment_karma`, title kept as comment meta, same status and date; replies counted and reported. Q&A → `tutor_q_and_a` comments on the course with the same parents, authors and dates.

### D10. Plumbing
- Orchestrator `classes/MasteriyoToTutorMigration.php`, AJAX `masteriyo_migrate_all_data_to_tutor` with `migrate_type` = `courses` / `enrollments` / `orders` (orders, then earnings, then withdrawals) / `reviews` (reviews, Q&A; wishlists run at the end of the enrollments step), each returning `{has_more, migrated, total, remaining, batch_size}` and filters `tlmt_masteriyo_{step}_migration_batch_size`.
- Modules under `inc/MasteriyoMigration/` (`CourseMeta`, `LessonMeta`, `CourseTaxonomies`, `Quizzes/QuizMigrator`, `Quizzes/QuestionMigrator`, `Product/NativePricing`, `Product/WCProduct`, `Enrollments`, `StudentProgress`, `QuizAttempts`, `Orders/OrderMigrator`, `Orders/StatusMapper`, `Orders/PaymentMethodMapper`, `Earnings/EarningCopier`, `Earnings/WithdrawMigrator`, `UserProfiles`, `ContentCleaner`, `Reviews`, `QuestionsAnswers`, `Announcements`, `Wishlists`), `MigrationTypes::MASTERIYO_TO_TUTOR = 'masteriyo_to_tutor'`, factory entries, and the shared `MigrationMap` class for D2.
- Loaded only when `MASTERIYO_VERSION` is defined or `learning-management-system/lms.php` is active. History is recorded through Masteriyo's own action `masteriyo_insert_tutor_migration_data` (the handler also checks `migration_vendor === 'masteriyo'`), because the LearnPress, LearnDash and LifterLMS handlers on the shared action write a row for any vendor. `wp_login` converts `masteriyo_instructor` users once history exists.

## Risks / Trade-offs

- [Regular price raised after a sale] → the order's sale discount is overstated, as in the WooCommerce path; documented in the report notes.
- [Copied earnings bypass Tutor's earnings code] → a future Tutor change to `tutor_earnings` columns could break the copier; it writes only the columns listed in D8 and is covered by an integration test that compares Tutor's instructor balance with Masteriyo's.
- [Withdrawal method names are free-form] → unmapped methods keep only their name, so the admin may need to ask the instructor for payout details again.
- [Answer text edited after attempts] → an attempt answer no longer matches a Tutor answer; it is stored as incorrect with the original text kept in `given_answer`, and counted in the report.
- [Masteriyo deactivated before enrollments/orders] → Masteriyo's tables still exist and are read with SQL, so later steps still work; only Masteriyo's own APIs are avoided for bulk reads.
- [Site that once migrated Tutor → Masteriyo] → Tutor may already have copies of the same courses. The course step reports Masteriyo courses that appear in Masteriyo's `masteriyo_migration_map` as cloned from Tutor, so the owner can decide; they are migrated like any other course.
- [Sample content] → Masteriyo's onboarding sample course (`_masteriyo_is_sample_content`) is migrated like any course and listed in the report so the owner can delete it.
- [Tutor enrollment period is a newer Tutor feature] → if the setting is absent in the installed Tutor version, closed courses and enrollment windows are reported instead of applied.

## Migration Plan

- Ships as a new Tools screen; nothing changes for the other migrations.
- Test on a copy of the site: seed Masteriyo data through Masteriyo's REST/models (courses with every free access mode, sale windows, sequential flow, every free question type, a bank question in two quizzes, enrollments active/inactive/expired and from a group, partial and full progress, attempts in both answer formats with retakes and a pending text answer, orders in every status with a sale, full refund and foreign currency, earnings with a non-default commission, withdrawals pending/approved/rejected with PayPal, bank and a custom method, reviews with a reply, Q&A threads, announcements, wishlists, guest rows), run every step twice, assert Tutor's UI and tables, and clean up. Repeat with a site time zone other than UTC and with Tutor native and WooCommerce monetization.
- Rollback: Masteriyo's tables and orders are untouched; converted posts can be reverted by type using the map table (`course` rows list the IDs), and Tutor rows created by the migration are identified through the same map.

## Open Questions (resolved during implementation)

- Closed courses: `_access_mode = close` maps to Tutor's `pause_enrollment`, which needs Tutor Pro's Enrollments add-on; without it the course stays open and the report says so.
- Bunny.net lesson videos are not migrated; the report names the lesson and its video URL, and the lesson text is kept.
- `_withdraw_method` and `_withdraw_method_preference` are arrays `{method: paypal|bank_transfer|e_check, paypal_email, physical_address, bank_name, account_name, account_number, iban, swift_code}`. Tutor's saved method is user meta `_tutor_withdraw_method_data`, `_tutor_withdraw_selected_method` and `_tutor_withdraw_method_data_{key}`.

## Implementation notes

Facts found while building and testing that differ from or add to the sections above:

- Wishlists run at the end of the enrollments step, after the students exist.
- Quiz and course `_duration` are minutes; instructor approval comes from the user's `user_status`; a `featured` course gets `_tutor_is_featured`.
- `mto-earning` posts store site time in `post_date_gmt` (a Masteriyo bug): UTC is `get_gmt_from_date( post_date )`.
- Refunded orders map to Tutor `cancelled` + `refunded`, as the sales spec says; Tutor's own full refund keeps the order status unless the enrollment is cancelled.
- Masteriyo stores no tax rate: the Tutor rate is worked out from the price before tax.
- Masteriyo's own side effects matter when seeding test data: a guest order takes over another student's enrollment on the same course, status-change hooks fire for any post with an order-like status, and the enrollment-expiry job revokes enrollments older than the course's duration in the background. Real sites can carry the results of these; the migration copies Masteriyo's data as it is.
