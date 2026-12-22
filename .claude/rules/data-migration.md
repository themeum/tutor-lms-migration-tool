---
paths:
  - "classes/**/*.php"
  - "inc/**/*.php"
  - "views/**/*.php"
  - "assets/js/**/*.js"
  - "openspec/**"
---

# Data migration rules (source LMS → Tutor LMS)

Rules for building or changing a migration in this plugin. They come from the Sensei migration (the most complete one) and from the bugs found in it and in the LearnDash, LearnPress and LifterLMS migrations. A new source LMS should follow them from the start; when you touch an older migration, bring the code you change in line with them.

"Must" rules exist because breaking them lost or corrupted data on a real migration. "Should" rules are the preferred pattern.

## 1. Scope: what a complete migration covers

A migration is complete only when each of these has been migrated and checked in Tutor's own UI, not just in the database:

| Domain | Tutor target |
|---|---|
| Courses (free and paid) | `courses` post, course meta, categories/tags, thumbnail, prerequisites |
| Curriculum | `topics` posts (sections/modules), lessons, quizzes, assignments (Tutor Pro) in source order |
| Lessons | `lesson` post, `_tutor_course_id_for_lesson`, preview flag `_is_preview`, video meta only for real video lessons |
| Quizzes | `tutor_quiz` post, `tutor_quiz_option`, rows in `tutor_quiz_questions` / `tutor_quiz_question_answers` |
| Pricing / product | Native: `_tutor_course_price_type`, `tutor_course_price`, `tutor_course_sale_price`, selling option. WooCommerce: product with `_tutor_product = yes` linked by `_tutor_course_product_id` |
| Instructors | `tutor_instructor` role, `_is_tutor_instructor`, `_tutor_instructor_status = approved`, `_tutor_instructor_approved`, one `_tutor_instructor_course_id` usermeta row per course (no duplicates) |
| Enrollments | `tutor_enrolled` post (author = student, parent = course, status `completed`), `_is_tutor_student`, linked to its order through `EnrollmentModel::ENROLLMENT_ORDER_ID_META` |
| Progress | `_tutor_completed_lesson_id_{lesson}` usermeta, `course_completed` comment (agent `TutorLMSPlugin`, unique hash content) |
| Quiz submissions | `tutor_quiz_attempts` + `tutor_quiz_attempt_answers`, instructor feedback in `attempt_info['question_feedback']` |
| Sales | Native orders + items + order meta (billing, history, source order ID), earnings, refunds, coupons, sale discounts |
| Subscriptions | Tutor plans and subscription orders (when Tutor Pro's subscription add-on is active) |
| Reviews | `tutor_course_rating` comments with `tutor_rating` meta |

Anything the source has that Tutor cannot represent must be listed in the migration's spec as out of scope and, where it affects a real record, logged at run time (see §6). Never drop it silently.

## 2. Step order and dependencies

Run the steps in this order. Each AJAX step must refuse to start (with a clear error) when the step it depends on has not run:

1. **Instructors**: convert source teacher roles at the first course batch, so courses are authored by Tutor instructors from the start.
2. **Courses**: curriculum, quizzes and questions, course meta, taxonomies, product/pricing.
3. **Enrollments**, then **progress and quiz attempts**, per student and course. Progress needs the question/answer ID map from step 2.
4. **Orders and earnings**, then link each order to its enrollments. Create a missing enrollment only for a paid order.
5. **Subscriptions** (plans are created with the course in step 2; subscription orders here).
6. **Reviews**.
7. **Record history once**: one `wp_tutor_migration` row per finished run, written by the source LMS's own handler only (see §7).

## 3. Source data (must)

- **Never delete or rewrite source data that Tutor does not replace.** Keep the source LMS's meta, tables, orders and statistics in place next to the new Tutor data. Later steps read it (enrollments and progress read source meta from posts already converted), and the site owner needs it to check results or roll back. The older migrations break this rule (see the table in §9); do not copy those patterns.
- The only accepted change to source rows is **in-place conversion** of a post that becomes the Tutor object (change of `post_type`, parent, order), so post IDs and every reference to them stay valid. Do it with `$wpdb->update` plus `clean_post_cache()`, not `wp_update_post()`, which fires both plugins' save hooks; never pass `post_status` when converting.
- **Keep the source's status, author, dates and order.** Do not force `publish` on lessons, quizzes or topics. Draft/private/pending content stays that way, and Tutor only counts published items toward progress, which is what the source did too.
- Read sources through the source plugin's own API when it exists (it decodes formats and knows storage switches). Fall back to direct SQL only for bulk reads, and then handle every storage the plugin supports (Sensei comment storage and custom tables, WooCommerce posts storage and HPOS).

## 4. Batching, idempotency and re-runs (must)

- **Every step is batched** and returns `{ has_more, migrated, total, remaining, batch_size }`. Batch size has a default and a filter `tlmt_{lms}_{step}_migration_batch_size`. Call `raise_migration_resource_limits()` at the start of each batch.
- **Pick one paging model per step:**
  - *Pending-query* (preferred): each batch selects rows that are not yet migrated (source post type still unconverted, or no marker meta) with `LIMIT n` and no offset.
  - *Offset over a stable list*: only when migrated rows stay in the result set (for example source orders that are kept and marked).
  Never combine an offset with a query that drops migrated rows; that skips records.
- **Idempotency marker for every migrated record**, written only after the record is complete:
  - Course: `_was_{lms}_course`.
  - Enrollment: `_tlmt_{lms}_enroll_user_{course}` (usermeta) plus `_tlmt_{lms}_enrollment_migrated` on the course.
  - Order: `_tlmt_{lms}_migrated_to_native_order_id` on the source order (the Tutor order ID, or `-1` with a `_tlmt_..._skip_reason`).
  - Tutor side: the source ID in Tutor order meta (`_tlmt_{lms}_order_id`).
  - Or, for a new source LMS, one row per source record in the map table `wp_tlmt_migration_map` (`MigrationMap`: entity, source ID → target ID, status `migrated` / `skipped` / `failed`, note). The step's pending query is then "source rows with no map row", and a failed row is cleared and retried at the step's next first batch. The Masteriyo flow works this way.
  Re-running a step must create nothing new.
- **Check before insert** for every Tutor row that has a natural key: enrollment (student + course), course completion, lesson completion, instructor-course link, quiz attempt (source attempt ID), review (source comment ID), order (source order ID).
- **A poison record must not stall the queue**: on failure, mark it as processed with a skip reason and log it, then continue. Do not delete it to get it out of the queue.
- The first batch (`{lms}_{step}_migration_start`) resets that step's counters and totals; the same option must not double as a counter for two steps at once.

## 5. Failure handling (must)

- Wrap **each record** (course, student-course pair, order) in `try/catch (\Throwable)`. One bad record never aborts the batch or returns a fatal AJAX response.
- **Course failures must not leave a half-migrated course that is skipped forever.** Either:
  - change the course's post type last, after topics, lessons, quizzes and meta succeed, and make every earlier sub-step idempotent so a retry does not duplicate topics or questions; or
  - convert first and revert the course and its children on failure.
  Never just mark a failed course as Tutor so the queue moves on.
- Use `ErrorHandler::set_error( $step, $message )` with the record's source ID and title, so the user can find it. Use `error_log` only in addition.
- Hook handlers in `ActionHandler` swallow and store exceptions; code that needs a step to succeed must check the result, not assume the hook worked.

## 6. Data mapping rules

### Curriculum
- Map source sections/modules to topics in source order; put items outside any section into one default topic, and course-level quizzes into the last topic. Keep `menu_order` from the source.
- An empty course (no lessons, no quizzes) still migrates as a course with no topics.
- A quiz with no migratable questions is skipped and logged, not created empty.

### Quizzes and questions
- Map each source question type explicitly; unknown or incomplete types are skipped and logged per question. Category/pool questions are expanded to their real questions.
- Question settings that Tutor checks with `=== '1'` must be the strings `'1'`/`'0'`.
- Write `tutor_quiz_option` the way Tutor 4 normalizes it: `limit_attempts_allowed = '1'` and `attempts_allowed` (0 = unlimited) for retakes, `enable_answer_reveal = '1'` for answer reveal, plus legacy keys only as a fallback for older Tutor.
- Keep explanations/feedback: question description, answer explanations, correct/incorrect feedback.
- Store a **source → Tutor question/answer ID map** (per quiz) when progress needs it to translate submitted answers. Do not depend on deleting source questions afterwards.

### Lessons
- Video meta (`_video`) only for real video lessons; a text lesson with a duration stays a text lesson.
- Strip the source plugin's own blocks and shortcodes from content, after extracting anything they carry (video, feedback).

### Pricing and products
- Go through `ProductFactory` with Tutor's `monetize_by`. Do not build WooCommerce or EDD products inline in the course walk.
- Native: regular and sale price, price type `paid` only when the regular price is above 0, selling option `one_time` unless it is a subscription course.
- WooCommerce: reuse the product the source already sells the course with; create a product only when there is none, with `_price` equal to the sale price when a sale is active.

### Enrollments and progress
- Enrollment date: the source's real enrollment or first-access date, written as site time in `post_date` and UTC in `post_date_gmt`. Use "now" only when the source has no date, and log it.
- `_is_tutor_student` is a Unix timestamp.
- Course completion only when the source says the course is complete; lesson completion with the source completion time.
- Quiz attempts: one Tutor attempt per source submission (retakes included), with every answer row, including unanswered (`is_correct = 0`) and skipped True/False. Manually graded types awaiting review get `is_correct = NULL` and attempt status `review_required`. Unsubmitted or in-progress source attempts are not migrated as finished attempts.

### Orders, earnings and money
- **Order date = source order date** (`created_at_gmt` UTC, converted with `get_gmt_from_date()` / `get_date_from_gmt()`; never `gmdate( strtotime() )`, because WordPress runs PHP in UTC).
- **Status from a mapper class** (see `LPMigration/Orders/StatusMapper`): every source status maps to Tutor `order_status` + `payment_status`. Only paid, refunded and partially refunded orders link enrollments; only paid orders create earnings.
- **Prices from what was paid on that order**, not the course's current price:
  - Item `regular_price` = regular price × quantity.
  - `sale_price` = paid price when lower than regular.
  - `discount_price` = price after the coupon.
  - Order `subtotal_price` = sum of regular prices.
  - Sale discount → `discount_amount` (flat, reason `Sale discount`).
  - Coupon → `coupon_code` + `coupon_amount`.
  - Refunds → `refund_amount`, `net_payment = total − refund`.
  - Check: subtotal − coupon − discount = total. A tax-inclusive store needs the tax-exclusive basis.
- Earnings through `Earnings::get_instance()->prepare_order_earnings()` then `remove_before_store_earnings()`. Never insert `tutor_earnings` rows by hand.
  - **Exception:** when the source records its own commission split per sale (Masteriyo's `mto-earning` posts), copy those rows (amounts, rates, fees, date) into `tutor_earnings`, with the order status mapped by the same status mapper, so each instructor's Tutor income and balance equal what the source paid out. Recalculating with Tutor's rate would change past earnings. Copy only earnings whose order was migrated, check the map before insert, and report paid orders that have no source earning.
- Billing address, payment method and transaction ID go into order meta when the source has them; add a `history` meta saying where the order came from.
- Guest orders (no user) are kept as sales history with `user_id = 0` and no enrollment.
- WooCommerce sources: read orders through `wc_get_order()` and meta through the order object, and check `OrderUtil::custom_orders_table_usage_is_enabled()` for SQL. Never assume `wp_posts` storage.

## 7. Plumbing

- Register the step's AJAX handler as `{lms}_migrate_all_data_to_tutor` with `migrate_type`. Start every handler with `tutor_utils()->checking_nonce()` and `Utils::check_course_access()`, and sanitize every `$_POST` value with `sanitize_text_field( wp_unslash() )`.
- `wp_ajax_insert_tutor_migration_data` is shared by every migration class. A handler must return early unless `migration_vendor` is its own; otherwise each loaded class writes a duplicate history row. Until the LearnDash, LearnPress and LifterLMS handlers check the vendor, a new source LMS should record history through its own action (`{lms}_insert_tutor_migration_data`), as Masteriyo does.
- Load a migration class only when its source plugin is active.
- New module classes go under `inc/{LMS}Migration/`, implement the interfaces in `inc/Interfaces/`, are selected by the factories with a new `MigrationTypes` constant, and run through the `tlmt_*_migrated` hooks.
- PHP 7.4 is the minimum (`Requires PHP` in the plugin header and `readme.txt`); don't use PHP 8-only syntax outside `inc/Seeders/`.

## 8. Testing a migration

Follow the Testing section of `CLAUDE.md`. For each domain in §1, write a WP-CLI integration script that:

- Builds source data through the source plugin's API: free and paid courses, sale price, coupon, sale + coupon, refund, draft content, retakes, every question type, pending manual grading, guest order.
- Runs the step **twice**; the second run must create nothing.
- Asserts the Tutor rows and what Tutor's UI shows (course builder, order details Payment box, gradebook, student dashboard).
- Covers each storage mode the source supports (for example Sensei comments and custom tables, WooCommerce HPOS and posts storage) and a site time zone other than UTC.
- Cleans up everything it created.

## 9. Where the existing migrations stand

Use the Sensei and Masteriyo flows as the reference. Known departures from these rules in the older flows, to fix when touching that code:

| Area | LearnDash | LearnPress | LifterLMS | Sensei | Masteriyo |
|---|---|---|---|---|---|
| Source deleted after migration | Transactions deleted after each attempt (even failed); quiz statistics deleted per attempt; the whole `learndash_pro_quiz_question` table emptied at the end | Native: source order, items and meta deleted | Native: source order and transactions deleted; section posts deleted | Kept (marker meta) | Kept (map table) |
| Failed course | Course post reverted, children left converted | No per-course catch: a throw aborts the batch, and the retry duplicates topics and questions | Marked as Tutor and never retried (`_tlmt_lif_course_migration_failed`) | No per-course catch; converted before enrollments/progress, so a later throw leaves a course that is never retried | Course post type changed last; a failed course stays a Masteriyo course and is retried whole |
| Item status forced to `publish` | No (SQL update keeps it) | No | Lessons, quizzes, assignments | Lessons and their quizzes (deferred fix) | No |
| Native order prices | Current course price, order date = now | Paid amounts, no coupon/sale split, no earnings rows | Paid amounts, coupon split, earnings | Paid amounts, sale + coupon split, earnings | Paid amounts, sale + order discount + tax split, refunds; earnings copied from the source split |
| WooCommerce path | — | Converts `lp_order` post to `shop_order` (breaks under HPOS); inline product creation | Inline product creation; `tutor_earnings` rows inserted by hand | Reads through `wc_get_order` (HPOS-safe) | Orders step skipped with a switch-to-native message; course products only |
| Quiz attempt answers | Yes (via ID map) | No answers, attempt only | No answers, attempt only | Yes, with feedback | Yes, with review notes |
| History handler vendor check | No | No | No | Yes | Yes, on its own action (`masteriyo_insert_tutor_migration_data`) |
| `_is_tutor_student` | Unix timestamp | Unix timestamp | Unix timestamp | Date string | Unix timestamp |
| Courses migrated | Only `publish` and `draft` | Every status | Every status | Every status | Every status |
