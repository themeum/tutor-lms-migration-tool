# CLAUDE.md

This file provides guidance to Claude Code (claude.ai/code) when working with code in this repository.

## What this is

A WordPress plugin that migrates another LMS's data into Tutor LMS: LearnDash (`ld`), LearnPress (`lp`), LifterLMS (`lif`), Sensei LMS (`sensei`) and Masteriyo (`masteriyo`, free plugin only), plus a WooCommerce → Tutor native sales-data migration. It needs Tutor LMS active and the source LMS's data in the same database (the Sensei and Masteriyo flows are only loaded when their plugin is active). Minimum PHP is 7.4 (`Requires PHP` in `readme.txt` and the plugin header), so avoid PHP 8-only syntax in shipped code; `inc/Seeders/` is dev tooling and already uses PHP 8 (`static` return types).

Rules for building or changing any migration (step order, keeping source data, idempotency, failure handling, money and date mapping, and where the LearnDash/LearnPress/LifterLMS flows still fall short) are in `.claude/rules/data-migration.md`. Follow them for new source LMSs.

## Commands

```bash
composer install                       # vendor/ is not committed; the plugin fatals without vendor/autoload.php
composer dump-autoload                 # after adding a class file under classes/ (classmap); inc/ is PSR-4 and needs nothing
phpcs --standard=phpcs.xml.dist <files>   # WordPress Coding Standards, text domain tutor-lms-migration-tool
phpcbf --standard=phpcs.xml.dist <files>
composer build                         # rm zips, composer i --no-dev, wp dist-archive (release zip)
```

Releases: pushing a git tag runs `.github/workflows/build-and-deploy-to-svn.yml` (composer --no-dev, deploy to WordPress.org SVN, GitHub release). Bump `TLMT_VERSION` in `tutor-lms-migration-tool.php`, plus `Stable tag` and `== Changelog ==` in `readme.txt` (the WordPress.org readme; `readme.md`'s changelog stops at 2.3.0).

### Testing

There is no PHPUnit suite. Migrations are verified as integration runs with WP-CLI on a site that has Tutor (+ Tutor Pro if relevant), the source LMS and WooCommerce active: seed source data, call the migrator, assert on Tutor's tables/meta, clean up.

```bash
wp eval-file path/to/script.php [args]     # $args available inside the script
wp eval '( new SenseiToTutorMigration() )->migrate_course( 123 );'   # migrate one Sensei course
```

- Build Sensei data through Sensei's own APIs where possible (`Sensei_Quiz::submit_answers_for_grading()`, `Sensei()->quiz->set_user_grades()`, `Sensei_Course_Manual_Enrolment_Provider::instance()->enrol_learner()`, `Sensei()->lesson_progress_repository`), so the data has Sensei's real encodings and statuses.
- Sensei has two progress storages and the migrator reads both; test both. Comment storage is the default. Custom tables (`wp_sensei_lms_progress`, `wp_sensei_lms_quiz_submissions/answers/grades`) are enabled per process with a `--require` file that filters `option_sensei-settings` to set `experimental_progress_storage => true`, `experimental_progress_storage_repository => 'custom_tables'`, `experimental_progress_storage_synchronization => true`.
- `inc/Seeders/SenseiCourseSeeder.php` builds a course quickly (`SenseiCourseSeeder::create()->seed_course()->with_module(1)->lesson(2)->quiz(3)`), but its data is not quite what Sensei writes: quizzes get no `post_parent` (Sensei needs it to save answers), multiple-choice right answers are strings instead of arrays, and retakes are stored as `'yes'` instead of `'on'`.
- Migration converts posts in place, so a migrated course can't be migrated again from the source. Use fresh seeded data per run and delete it afterwards (Tutor quiz tables are keyed by the old quiz IDs).
- Masteriyo has a full WP-CLI suite in `tests/masteriyo/`. Each test needs a fresh seed, because courses convert in place:
  ```bash
  wp eval-file tests/masteriyo/cleanup.php && wp eval-file tests/masteriyo/seed.php
  wp eval-file tests/masteriyo/test-courses.php native   # or wc; also test-learners, test-sales, test-reviews, test-plumbing
  wp eval-file tests/masteriyo/test-full.php native      # all four steps twice; or wc
  wp eval-file tests/masteriyo/cleanup.php
  ```
  The tests limit runs to seeded courses with the `tlmt_masteriyo_course_where` filter, so the site's own Masteriyo courses are never migrated. A browser run through the admin screen needs the same filter in a temporary mu-plugin. `tests/masteriyo/make-admin.php` creates a test admin and writes its password to the gitignored `tests/masteriyo/.test-admin`; cleanup deletes the admin.
- Local by Flywheel: WP-CLI needs the site's MySQL socket, e.g. `php -d "mysqli.default_socket=$HOME/Library/Application Support/Local/run/<site-id>/mysql/mysqld.sock" $(which wp) ...`; add `--skip-plugins --skip-themes` for plain DB queries.

## Architecture

**Bootstrap.** `tutor-lms-migration-tool.php` creates the `wp_tutor_migration` history table on activation, starts `TutorLMSMigrationTool` (which instantiates the per-LMS classes in `classes/` only when their source plugin is active) and, on `plugins_loaded`, `inc/Init.php` (`ActionHandler` + WooCommerce→native sales migration). It also converts each source LMS's instructor role to `tutor_instructor` on `wp_login`, once that LMS's migration is recorded in history.

**Two code layers.**
- `classes/*ToTutorMigration.php`: one orchestrator per source LMS (global namespace, composer classmap). Each registers `wp_ajax_*` handlers called by the admin screens in `views/migration_*.php` (Tutor → Tools page added through the `tutor_tool_pages` filter), and does the course/lesson/quiz walk.
- `inc/` (`Themeum\TutorLMSMigrationTool\`, PSR-4): per-LMS modules (`LDMigration/`, `LPMigration/`, `LIFMigration/`, `SenseiMigration/`, `MasteriyoMigration/`) implementing the interfaces in `inc/Interfaces/`, picked through factories in `inc/Factories/` by a `MigrationTypes` constant (`learndash_to_tutor`, `learnpress_to_tutor`, `lifter_to_tutor`, `sensei_to_tutor`, `masteriyo_to_tutor`) and, where it matters, Tutor's `monetize_by` option (`ProductFactory`: native `tutor` vs `wc`).

**Hook pipeline.** Orchestrators fire actions that `inc/ActionHandler.php` routes to the factories: `tlmt_course_migrated` (post meta → taxonomies → subscription plans, at priorities 10/15/20), `tlmt_lesson_migrated` and `tlmt_quiz_migrated` (meta via `PostMetaFactory`/`tlmt_get_meta_obj()`), `tlmt_attach_product`, `tlmt_student_progress_migrated`. Exceptions from the meta step are caught and stored, not thrown. Errors shown to the user go through `ErrorHandler::set_error( $type, $msg )` (option `ErrorHandler::MIGRATION_ERR_OPT_NAME`).

**In-place conversion.** Source posts become Tutor posts by changing `post_type` with direct `$wpdb->update` (Sensei `course`→`courses`, lessons parented to new `topics` posts, `quiz`→`tutor_quiz`), so post IDs are kept and Tutor quiz/attempt rows reuse the old quiz IDs. Source meta stays in place next to the new Tutor meta; later steps (enrollments, progress, attempts) read the source meta from already-converted posts. Batches count "remaining" as posts still of the source type, and progress counters live in options such as `_tutor_migrated_items_count`.

**Sensei flow** (`SenseiToTutorMigration::migrate_course()`, AJAX `sensei_migrate_all_data_to_tutor` with `migrate_type` = courses / enrollments / orders / reviews):
1. Modules (`module` terms, `_module_order`) → topics; module lessons, then lessons outside any module (into a default topic), then course quizzes not tied to a lesson ("standalone", put in the last topic).
2. Lesson quiz → `Quizzes\QuizMigrator` (in-place quiz + `tutor_quiz_option`) → `Quizzes\QuestionMigrator` (rows in `tutor_quiz_questions` / `tutor_quiz_question_answers`). Category questions (`multiple_question` placeholders) are expanded to the whole category, incomplete or untranslatable questions are skipped, and a quiz with nothing to migrate is skipped and logged.
3. `tlmt_course_migrated` → `SenseiMigration\CourseMeta` (monetization flags, open access, duration, video…), taxonomies.
4. Product step: `Product\NativePricing` (writes `tutor_course_price` / `tutor_course_sale_price`) or `Product\WCProduct` (links `_tutor_course_product_id`).
5. `Enrollments` → `tutor_enrolled` posts; `StudentProgress` → lesson/course completions and quiz attempts (`tutor_quiz_attempts`, `tutor_quiz_attempt_answers`, feedback in `attempt_info['question_feedback']` keyed by attempt answer ID), reading Sensei tables first and comment storage for anything not in them.

**Masteriyo flow** (`MasteriyoToTutorMigration`, AJAX `masteriyo_migrate_all_data_to_tutor` with `migrate_type` = courses / enrollments / orders / reviews; each later step refuses to start before courses are migrated). Unlike the older flows, it marks progress in a map table, `wp_tlmt_migration_map` (`MigrationMap`: lms, entity, source ID → target ID, status migrated/skipped/failed, note). Each step's pending query is "rows with no map row", re-runs create nothing, and failed rows are retried on the next first batch. Problems that are not failures go to a report (`Helper::report()`, option `tlmt_masteriyo_report`), kept in the backend only; the screen does not display it.
1. Courses (`CourseMigrator`): sections → topics, lessons, quizzes and questions (`Quizzes\QuestionMigrator`), meta, taxonomies, price (`Product\NativePricing` / `WCProduct`), announcements. The course's own post type changes last, so a course that fails part-way stays a Masteriyo course and is retried whole.
2. Enrollments (`Enrollments`): `user_course` rows → `tutor_enrolled`, then `StudentProgress` and `QuizAttempts` per student and course, then `Wishlists`.
3. Orders (`Orders\SalesStep`, Tutor native monetization only): orders, `tutor_customers` billing records, earnings copied from `mto-earning` (`Earnings\EarningCopier`), withdrawals and saved payout methods (`Earnings\WithdrawMigrator`).
4. Reviews (`Reviews`): `mto_course_review` → `tutor_course_rating`, `mto_course_qa` → `tutor_q_and_a` (copies; the Masteriyo comments stay).

History goes through Masteriyo's own `masteriyo_insert_tutor_migration_data` action, because the LearnPress, LearnDash and LifterLMS handlers on the shared action write a row for any vendor. The OpenSpec change is `openspec/changes/masteriyo-to-tutor-migration/`.

## Masteriyo data gotchas

- Masteriyo has no `processing` order status. Change a seeded order's status with `masteriyo_get_order( $id )->update_status()`; `set_status()` plus `save()` on the creating object does not persist it. An order save validates its course IDs.
- Masteriyo keeps one `user_course` row per user and course, and `_order_id` points at the latest order. Its order hooks find the enrollment by customer and course. With customer 0 (guest) the user filter is dropped, so a guest order on a course takes over another student's enrollment, or creates a `user_id = 0` row when the course has none.
- Courses with an enrollment duration get Action Scheduler jobs (`masteriyo/job/process_course_enrollment_expiration`, `expire_single_enrollment`) that revoke expired enrollments in the background. Seed active enrollments inside the duration, and unschedule the jobs on cleanup.
- `mto-earning` posts store site time in `post_date_gmt` (a Masteriyo bug): UTC is `get_gmt_from_date( post_date )`. Earnings are copied with their own split (`commission_type` `percentage` → Tutor `percent`), not recalculated with Tutor's rate.
- Withdrawal method data is an array `{method: paypal|bank_transfer|e_check, …}` in `_withdraw_method` (also the user's `_withdraw_method_preference`); `swift_code` maps to Tutor's `swift`.
- Quiz attempt answers are serialized per question `{answered, correct, points, …}`. Old attempts store only the answer value and are graded again. Sortable answers are `[{name}]`.
- Reviews keep their rating in `comment_karma` and the title in `_title` comment meta.
- Durations are in minutes; instructor approval comes from `user_status`; a closed course maps to `pause_enrollment`; featured → `_tutor_is_featured`; announcements are `mto-announcement` posts.

## Sensei data gotchas

- Lesson/quiz status lives in `sensei_lesson_status` comments (`comment_approved` = `in-progress`, `ungraded`, `passed`, `failed`, `graded`, `complete`). A finished quiz lesson is `passed`/`graded`, not `complete`; `failed` also counts as complete when the quiz's `_pass_required` is empty. The table storage maps these to `complete`/`in-progress`.
- Answers are `base64_encode( maybe_serialize( $answer ) )`; instructor feedback is `base64_encode( $text )`. PHP's strict `base64_decode()` still accepts plain text with spaces, so only decode values that round-trip exactly and produce valid UTF-8; invalid UTF-8 makes `$wpdb->update` fail and drop the whole value.
- Sensei custom tables store dates in UTC; Tutor stores site time (`get_date_from_gmt()`).
- A quiz is linked to its lesson by `post_parent` plus `_lesson_quiz` / `_quiz_lesson`; questions by multiple `_quiz_id` meta rows and `_quiz_question_order{quiz_id}`. A course can have several `_course_woocommerce_product` rows. Retakes are `_enable_quiz_reset = 'on'`.
- Question text and answer feedback can be Gutenberg blocks in the question's `post_content` (`sensei-lms/question-description`, `sensei-lms/quiz-question-feedback-correct|incorrect`); older questions use `_answer_feedback` meta.

## Tutor-side gotchas

- Tutor 4 normalizes quiz settings in `TUTOR\Quiz::normalize_quiz_settings()`: retakes need `limit_attempts_allowed = '1'` (`attempts_allowed` 0 = unlimited) and answer reveal `enable_answer_reveal = '1'`; the legacy `feedback_mode` is only a fallback for older Tutor.
- Any `_video` meta on a lesson makes Tutor show it as a video lesson; don't write `_video` for text lessons.
- Manually graded question types (`open_ended`, `short_answer`) get `is_correct = NULL` in attempt answers while pending.
- Tutor counts only published lessons/quizzes toward course progress.

## OpenSpec

Feature work is specified with OpenSpec (`openspec/`, schema `spec-driven`); the Sensei migration's proposal, design, specs and task list are in `openspec/changes/sensei-to-tutor-migration/`, the Masteriyo one's in `openspec/changes/masteriyo-to-tutor-migration/`. Agent workflows for proposing, applying, syncing and archiving changes are in `.agents/skills/openspec-*` and `.agents/workflows/opsx-*`.
