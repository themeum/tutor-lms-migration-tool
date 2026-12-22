# Tasks

## 1. Foundation

- [x] 1.1 Add `MigrationTypes::MASTERIYO_TO_TUTOR`, the `inc/MasteriyoMigration/` namespace skeleton and factory entries; verify `composer dump-autoload` succeeds and `tlmt_get_meta_obj()` / `ProductFactory::create()` return Masteriyo objects for the new type.
- [x] 1.2 Add the shared `MigrationMap` class and `{prefix}tlmt_migration_map` table (created on demand with `dbDelta`, unique source key); verify with a WP-CLI script that insert, lookup, `NOT EXISTS` pending queries and clearing `failed` rows work, and that a second create call is a no-op.
- [x] 1.3 Add `classes/MasteriyoToTutorMigration.php`, load it only when Masteriyo is active, register `masteriyo_migrate_all_data_to_tutor` (nonce + course access + sanitized `migrate_type`) and a history handler that ignores other vendors; verify the Tools entry appears only with Masteriyo active, a bad nonce is refused, and one run writes one history row.
- [x] 1.4 Add `views/migration_masteriyo.php` and admin JS for the four steps in order with batching and per-step error reporting, plus the live progress and reset-counter endpoints the Sensei screen uses; verify in the browser that each step calls the next only when `has_more` is false and that errors from `ErrorHandler` are listed. (Browser run on the seed: the four steps ran in order to the end and the report was listed. No record failed, so the error list was not seen in the browser; failures are covered by the WP-CLI tests.)
- [x] 1.5 Write the WP-CLI seed and cleanup scripts for Masteriyo test data (through Masteriyo's models/REST so encodings are real), covering the cases in design.md Migration Plan; verify cleanup leaves no seeded rows.

## 2. Course content

- [x] 2.1 Instructors: `Utils::convert_all_masteriyo_instructors_to_tutor_instructors()`, approved vs pending mapping, profile photo/bio/Facebook/website through `UserProfiles` without overwriting Tutor values, `masteriyo_manager` users reported, one `_tutor_instructor_course_id` per course, `wp_login` conversion after history exists; verify with seeded approved and pending instructors, including a second run that adds no duplicate links.
- [x] 2.2 Taxonomies: `course_cat` → `course-category`, `course_tag` → `course-tag` with hierarchy and slug reuse; verify nested categories and an existing same-slug Tutor term.
- [x] 2.3 `CourseMeta`: featured flag, duration, level (with `all_levels` fallback and report), benefits, intro video, maximum students, enrollment expiry, enrollment window, sequential flow → Tutor Pro content drip (and report without it), report of settings with no Tutor equivalent; verify each field in Tutor's course builder.
- [x] 2.4 Pricing: access modes (open/public, need registration, one-time with open/expired/future sale windows, closed, and a leftover recurring course → one-time + report) for native monetization; confirm a closed course blocks new enrollment and keeps existing students (design Open Questions); and `_wc_product_id` linking for WooCommerce monetization; verify the course card price and Tutor's course price meta for each case.
- [x] 2.5 Questions: `QuestionMigrator` for every type in design D4, bank questions copied per quiz with that quiz's order, explanation/feedback, answer ID map, skip-and-report for ImageToImage, Pro types (fill-in-the-blanks, audio, video) and unreadable answers; verify each type in Tutor's quiz builder and by taking the quiz as a student, and that a re-run adds no questions.
- [x] 2.6 Quiz options: pass mark (points → percent), time limit, attempts (0 = unlimited), randomization, reveal mode through Tutor 4's normalized settings; verify in the quiz settings screen and the student quiz view.
- [x] 2.7 Lessons: video by source (including Bunny.net with and without Tutor's integration), playback time, text lessons without `_video`, preview, attachments from download materials/PDF/audio, H5P shortcodes kept, report for live-stream, Google Meet and SCORM lessons; verify a lesson of each kind in the course player.
- [x] 2.8 Course walk: in-place conversion of sections, lessons, quizzes and finally the course, `_tutor_course_id_for_lesson` on every lesson, `ContentCleaner` removing Masteriyo blocks and shortcodes (keeping H5P) with a report entry; keeping status/author/dates/order; per-course `try/catch` with `failed` map rows and retry on the next run; verify a seeded broken course does not stop the batch, is retried, and that draft lessons stay draft.
- [x] 2.9 Announcements: `mto-course-announcement` → `tutor_announcements` on the course; verify they appear on the course page with original dates.
- [ ] 2.10 Run the courses step twice on the full seed and on this site's sample course; verify course count, topic/lesson/quiz/question counts and order match Masteriyo and that the second run changes nothing. (Done on the seed, in test-courses and test-full. Not run on the site's own sample course, because the migration converts it in place and it could not be restored afterwards.)

## 3. Learner data

- [x] 3.1 `Enrollments`: pending query on `masteriyo_user_items`, active/inactive/expired mapping, UTC → site time dates, `_is_tutor_student`, `_order_id` kept for order linking, `_tutor_enrolled_by`, student profile photo and bio, group enrollments migrated and groups reported, guest rows skipped and counted, role-only students; verify on a non-UTC site and with a second run.
- [x] 3.2 `StudentProgress`: completed lessons and course completions with original times, started items and video positions not migrated, a retaken course migrating only its latest run; verify Tutor's progress bar and completion for partial and complete students.
- [x] 3.3 `QuizAttempts`: ended and pending attempts only, both answer formats (old format re-graded from the answer text), pass/fail from the pass mark, answer-text matching for every migrated type, missing-question rows, pending review state, awarded points and instructor notes as feedback; verify in Tutor's quiz attempt details (student and instructor views) including retakes.
- [x] 3.4 Enrollments step refuses to run before courses; verify the error message and that nothing is written.
- [x] 3.5 `Wishlists`: `mto-wishlist-item` → `_tutor_course_wishlist`, no duplicates on re-run, guest and unmigrated-course items skipped; verify the student's Tutor wishlist page.

## 4. Sales data

- [x] 4.1 `StatusMapper` for every Masteriyo order status; verify each mapping with a seeded order.
- [x] 4.2 `OrderMigrator`: course lines through `Helper::get_order_item_prices()` (regular price never below the paid price), discount, tax, full refunds, currency handling, guest orders, billing/payment/transaction meta, order notes and source note as history, map rows, Pro coupon lines counted only; verify the order details Payment box adds up for no sale, sale, price raised after a sale, full refund and foreign-currency cases.
- [x] 4.3 Enrollment links: `_tutor_enrolled_by_order_id` for paid/refunded orders, missing enrollment created only for paid ones; verify the enrollment order links.
- [x] 4.4 `EarningCopier`: one `tutor_earnings` row per `mto-earning` with copied amounts and rates and the mapped Tutor order status, none for orders without one, map check before insert; verify with Tutor's commission rate set different from Masteriyo's that each instructor's Tutor earnings and balance equal Masteriyo's, and that a second run adds nothing.
- [x] 4.5 `WithdrawMigrator`: amount, status, dates, method mapped by name into Tutor's `method_data` format with every value sanitized, unknown methods kept by name, saved payout methods, rejection reasons in the report; confirm Masteriyo's method formats and Tutor's saved-method meta (design Open Questions); verify the instructor's withdrawal history and available balance in Tutor.
- [x] 4.6 `PaymentMethodMapper` for every free gateway and unknown keys; `tutor_customers` rows from `_billing_*` through the shared `Customers` code, existing rows kept; verify the order list's method column and a pre-filled Tutor checkout for a migrated buyer.
- [x] 4.7 Orders step under WooCommerce monetization returns the switch-to-native message and migrates nothing; verify WooCommerce orders for WooCommerce-sold courses are unchanged and linked through the course product.
- [x] 4.8 `Reviews`: rating, text, title, status and date; replies reported; verify course rating averages. `QuestionsAnswers`: threaded Q&A; verify the Q&A tab shows questions with replies in order. Verify both with a second run.

Group 4 is checked in the database and through Tutor's own models (`OrderModel::get_refund_amount`, `WithdrawModel::get_withdraw_summary`, `get_course_rating`) by `tests/masteriyo/test-sales.php` and `test-reviews.php`. The screens named above (order Payment box, checkout pre-fill, Q&A tab, withdrawal history) are checked in the 5.1 browser run. Earnings are copied, not recalculated, so Tutor's own commission rate does not affect them.

## 5. Integration and release

- [x] 5.1 Full run of all four steps on the seed, twice, with Tutor native monetization and again with WooCommerce monetization; verify the step report lists every unsupported item and that Masteriyo's tables, orders and comments hold the same rows before and after.
- [x] 5.2 Seed leftover Masteriyo Pro data (a coupon, a recurring course, a fill-in-the-blanks question, an `mto-order-refund`) and verify it is counted in the report and never migrated.
- [x] 5.3 phpcs on all new and changed files with `phpcs.xml.dist`; verify no new errors.
- [x] 5.4 Update `readme.txt` (supported LMS list, changelog), `CLAUDE.md` (Masteriyo flow and gotchas) and `.claude/rules/data-migration.md` (comparison table, plus the §6 exception allowing earnings to be copied from a source that records its own commission split, per design D8); verify the documented WP-CLI test commands run as written.

## Workflow follow-up

- Archive the change after review so the four capability specs move to `openspec/specs/`.
