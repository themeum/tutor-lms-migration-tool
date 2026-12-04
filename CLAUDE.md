# CLAUDE.md

This file provides guidance to Claude Code (claude.ai/code) when working with code in this repository.

## What this is

A WordPress plugin that migrates another LMS's data into Tutor LMS: LearnDash (`ld`), LearnPress (`lp`), LifterLMS (`lif`) and Sensei LMS (`sensei`), plus a WooCommerce → Tutor native sales-data migration. It needs Tutor LMS active and the source LMS's data in the same database (the Sensei flow is only loaded when Sensei is active). Minimum PHP is 7.4 (`Requires PHP` in `readme.txt` and the plugin header), so avoid PHP 8-only syntax in shipped code; `inc/Seeders/` is dev tooling and already uses PHP 8 (`static` return types).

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
- Local by Flywheel: WP-CLI needs the site's MySQL socket, e.g. `php -d "mysqli.default_socket=$HOME/Library/Application Support/Local/run/<site-id>/mysql/mysqld.sock" $(which wp) ...`; add `--skip-plugins --skip-themes` for plain DB queries.

## Architecture

**Bootstrap.** `tutor-lms-migration-tool.php` creates the `wp_tutor_migration` history table on activation, starts `TutorLMSMigrationTool` (which instantiates the per-LMS classes in `classes/` only when their source plugin is active) and, on `plugins_loaded`, `inc/Init.php` (`ActionHandler` + WooCommerce→native sales migration). It also converts each source LMS's instructor role to `tutor_instructor` on `wp_login`, once that LMS's migration is recorded in history.

**Two code layers.**
- `classes/*ToTutorMigration.php`: one orchestrator per source LMS (global namespace, composer classmap). Each registers `wp_ajax_*` handlers called by the admin screens in `views/migration_*.php` (Tutor → Tools page added through the `tutor_tool_pages` filter), and does the course/lesson/quiz walk.
- `inc/` (`Themeum\TutorLMSMigrationTool\`, PSR-4): per-LMS modules (`LDMigration/`, `LPMigration/`, `LIFMigration/`, `SenseiMigration/`) implementing the interfaces in `inc/Interfaces/`, picked through factories in `inc/Factories/` by a `MigrationTypes` constant (`learndash_to_tutor`, `learnpress_to_tutor`, `lifter_to_tutor`, `sensei_to_tutor`) and, where it matters, Tutor's `monetize_by` option (`ProductFactory`: native `tutor` vs `wc`).

**Hook pipeline.** Orchestrators fire actions that `inc/ActionHandler.php` routes to the factories: `tlmt_course_migrated` (post meta → taxonomies → subscription plans, at priorities 10/15/20), `tlmt_lesson_migrated` and `tlmt_quiz_migrated` (meta via `PostMetaFactory`/`tlmt_get_meta_obj()`), `tlmt_attach_product`, `tlmt_student_progress_migrated`. Exceptions from the meta step are caught and stored, not thrown. Errors shown to the user go through `ErrorHandler::set_error( $type, $msg )` (option `ErrorHandler::MIGRATION_ERR_OPT_NAME`).

**In-place conversion.** Source posts become Tutor posts by changing `post_type` with direct `$wpdb->update` (Sensei `course`→`courses`, lessons parented to new `topics` posts, `quiz`→`tutor_quiz`), so post IDs are kept and Tutor quiz/attempt rows reuse the old quiz IDs. Source meta stays in place next to the new Tutor meta; later steps (enrollments, progress, attempts) read the source meta from already-converted posts. Batches count "remaining" as posts still of the source type, and progress counters live in options such as `_tutor_migrated_items_count`.

**Sensei flow** (`SenseiToTutorMigration::migrate_course()`, AJAX `sensei_migrate_all_data_to_tutor` with `migrate_type` = courses / enrollments / orders / reviews):
1. Modules (`module` terms, `_module_order`) → topics; module lessons, then lessons outside any module (into a default topic), then course quizzes not tied to a lesson ("standalone", put in the last topic).
2. Lesson quiz → `Quizzes\QuizMigrator` (in-place quiz + `tutor_quiz_option`) → `Quizzes\QuestionMigrator` (rows in `tutor_quiz_questions` / `tutor_quiz_question_answers`). Category questions (`multiple_question` placeholders) are expanded to the whole category, incomplete or untranslatable questions are skipped, and a quiz with nothing to migrate is skipped and logged.
3. `tlmt_course_migrated` → `SenseiMigration\CourseMeta` (monetization flags, open access, duration, video…), taxonomies.
4. Product step: `Product\NativePricing` (writes `tutor_course_price` / `tutor_course_sale_price`) or `Product\WCProduct` (links `_tutor_course_product_id`).
5. `Enrollments` → `tutor_enrolled` posts; `StudentProgress` → lesson/course completions and quiz attempts (`tutor_quiz_attempts`, `tutor_quiz_attempt_answers`, feedback in `attempt_info['question_feedback']` keyed by attempt answer ID), reading Sensei tables first and comment storage for anything not in them.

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

Feature work is specified with OpenSpec (`openspec/`, schema `spec-driven`); the Sensei migration's proposal, design, specs and task list are in `openspec/changes/sensei-to-tutor-migration/`. Agent workflows for proposing, applying, syncing and archiving changes are in `.agents/skills/openspec-*` and `.agents/workflows/opsx-*`.
