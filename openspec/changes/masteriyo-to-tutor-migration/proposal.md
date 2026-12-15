# Proposal: Masteriyo LMS to Tutor LMS Migration

## Why

Site owners on Masteriyo LMS (plugin `learning-management-system`, analyzed at version 3.5.2) have no way to move to Tutor LMS without rebuilding courses by hand and losing their students' history. Masteriyo already ships a Tutor → Masteriyo migrator, so offering the reverse path keeps Tutor competitive for these sites.

## Scope: Masteriyo free only

The migration covers the free Masteriyo plugin and the add-ons it ships (all marked `Plan: Free`). Features that need Masteriyo Pro are ignored: coupons, partial refunds, recurring/subscription courses, course bundles, assignments, the fill-in-the-blanks, audio and video question types, content drip by date or days, multiple instructors per course, and Zoom. Data of that kind found on a site is reported, never migrated.

## What Changes

A new Masteriyo → Tutor migration on the plugin's Tools page, loaded only when Masteriyo is active. It follows the rules in `.claude/rules/data-migration.md`: steps run in order (courses → enrollments and progress → orders and earnings → reviews, Q&A and wishlists), every step is batched and safe to re-run, failures are reported per record, and Masteriyo's own data is kept.

What it migrates, based on Masteriyo's real storage:

- **Courses** (`mto-course`): status, author, content, thumbnail, featured flag, `course_cat` → Tutor categories, `course_tag` → tags, difficulty → Tutor level, duration, highlights → benefits, intro video, enrollment limit, enrollment expiration, enrollment open/close dates, access mode (open, need registration, one-time paid, closed) and prices. Sequential course flow becomes Tutor Pro content drip when available.
- **Curriculum**: `mto-section` → Tutor topics; `mto-lesson` and `mto-quiz` items inside each section keep their mixed order.
- **Lessons**: content, video by source (self-hosted, YouTube, Vimeo, external, embed, Bunny.net when Tutor's Bunny.net integration is active), playback time, preview flag, download materials and PDF → Tutor attachments, audio file → attachment, H5P shortcodes kept in content. Masteriyo's own blocks and shortcodes are removed from content and reported.
- **Quizzes and questions**: pass mark (points or percentage), time limit, attempts, randomization, reveal mode. The six free question types (true-false, single-choice, multiple-choice, sortable, text matching, text-answer) map to Tutor types; questions shared by several quizzes through the question bank are copied into each quiz.
- **Instructors and students**: `masteriyo_instructor` users (and course authors) become Tutor instructors with their approval state; `masteriyo_student` users become Tutor students. Profile picture, bio, Facebook and website URL go to the Tutor profile; billing details become Tutor customer records.
- **Enrollments** (`masteriyo_user_items`) with real dates, expiry, active/inactive state, how they were made, and the order they came from.
- **Progress** (`masteriyo_user_activities`): lesson completion and course completion with their dates.
- **Quiz attempts** (`masteriyo_quiz_attempts`): every submitted attempt, including retakes, with its per-question answers, points, manual review state and instructor notes.
- **Orders** (`mto-order` + `masteriyo_order_items`): under Tutor native monetization they become Tutor orders with status, real dates, prices, sale discount, tax, full refunds, billing, payment method (mapped to readable names), transaction ID and order notes. Masteriyo courses sold through WooCommerce keep their WooCommerce product and orders.
- **Earnings** (`mto-earning`, revenue-sharing add-on): copied as Masteriyo recorded them, so every instructor's balance stays the same.
- **Withdrawals** (`mto-withdraw`, revenue-sharing add-on): pending, approved and rejected requests with amount, date and method, plus each instructor's saved payout method.
- **Reviews** (`mto_course_review`, rating in `comment_karma`) and **course Q&A** (`mto_course_qa`, threaded).
- **Announcements** (`mto-course-announcement` add-on) → Tutor announcements.
- **Wishlists** (`mto-wishlist-item` add-on) → Tutor wishlist.

Not migrated, and reported when found: image-to-image matching questions, group courses (members' own enrollments still migrate), SCORM packages, Google Meet and live-stream lessons, lesson/quiz reviews, replies to course reviews, guest enrollments and progress, the Masteriyo manager role, video resume positions, the quiz grading policy, cohort mode and course start/end dates, certificate templates, Masteriyo's earnings maturity period and withdrawal rejection reasons, display and integration settings, notifications, carts, sessions and webhooks, and every Masteriyo Pro feature listed above.

## Capabilities

### New Capabilities

- `masteriyo-migration-run`: How a Masteriyo migration is started, ordered, batched, resumed, re-run and reported, and what it guarantees about Masteriyo's own data.
- `masteriyo-course-migration`: Courses, curriculum, lessons, quizzes, questions, pricing, instructors, taxonomies and announcements.
- `masteriyo-learner-migration`: Student roles, enrollments, lesson and course progress, quiz attempts with answers, and wishlists.
- `masteriyo-sales-migration`: Orders, order items, full refunds, earnings, withdrawals, WooCommerce-sold courses, reviews and course Q&A.

### Modified Capabilities

None.

## Impact

- **New code**: `classes/MasteriyoToTutorMigration.php` (orchestrator and AJAX steps), `inc/MasteriyoMigration/` modules, a `MigrationTypes::MASTERIYO_TO_TUTOR` constant and factory entries, `views/migration_masteriyo.php` and its admin JS, and a Tools page entry through `tutor_tool_pages`.
- **Shared code**: `classes/TutorLMSMigrationTool.php` (load the class only when Masteriyo is active), `wp_login` instructor conversion in `tutor-lms-migration-tool.php`, `ActionHandler` meta/taxonomy routing, `Utils` (bulk Masteriyo instructor conversion).
- **Migration rules**: `.claude/rules/data-migration.md` gains an exception allowing earnings to be copied from a source LMS that records its own commission split (see design D8).
- **Database**: writes to Tutor's posts/meta and tables (`tutor_quiz_*`, `tutor_orders*`, `tutor_earnings`, `tutor_withdraws`); reads Masteriyo's posts, `masteriyo_*` tables and comments. Masteriyo's tables are never modified or emptied.
- **Dependencies**: Tutor LMS; Tutor Pro only for content drip (sequential flow); the Tutor Bunny.net integration only for Bunny.net videos; WooCommerce only for WooCommerce-sold courses.
- **Release**: readme and changelog entries listing Masteriyo as a supported source.
