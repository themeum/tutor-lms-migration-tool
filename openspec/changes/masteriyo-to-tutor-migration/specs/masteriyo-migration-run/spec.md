# Spec Delta

## Purpose

Defines how a Masteriyo to Tutor migration is offered, ordered, batched, resumed, re-run and reported, and what it guarantees about the data Masteriyo keeps.

## ADDED Requirements

### Requirement: Migration is offered only when Masteriyo is active
The Tools page SHALL show a Masteriyo migration screen, and its AJAX steps SHALL be registered, only when the Masteriyo plugin is active. Every step SHALL verify the Tutor nonce and require a user who can manage courses.

#### Scenario: Masteriyo inactive
- **WHEN** an administrator opens Tutor's Tools page on a site without Masteriyo active
- **THEN** no Masteriyo migration screen is listed and the Masteriyo AJAX actions are not registered

#### Scenario: Request without a valid nonce
- **WHEN** a Masteriyo migration step is called without a valid Tutor nonce or by a user without course-management rights
- **THEN** the step is refused and nothing is written

### Requirement: Steps run in dependency order
The migration SHALL run its steps in this order: courses, enrollments with progress and quiz attempts, orders with earnings and withdrawals, reviews with course Q&A and wishlists. A step SHALL refuse to start, with a message naming the missing step, when the step it depends on has not completed.

#### Scenario: Enrollments before courses
- **WHEN** the enrollments step is requested and no Masteriyo course has been migrated yet
- **THEN** the step returns an error asking the user to migrate courses first and writes nothing

#### Scenario: Full run
- **WHEN** the user starts a migration from the Masteriyo screen
- **THEN** courses, enrollments, orders and community data run one after another, each starting only after the previous one reports no more work

### Requirement: Every step is batched and reports progress
Each step SHALL process a bounded batch per request and return whether more work remains, how many records are migrated, the total, and the remaining count. The batch size SHALL have a default and be adjustable by a filter.

#### Scenario: Large site
- **WHEN** a site has more records than one batch holds
- **THEN** the step returns `has_more` true with migrated, total and remaining counts, and the screen requests the next batch until `has_more` is false

### Requirement: Re-running a step creates nothing new
Each migrated record SHALL carry a marker so that running any step again, or resuming after an interrupted run, SHALL NOT create duplicate Tutor courses, topics, questions, enrollments, completions, attempts, orders, earnings, withdrawals, reviews, Q&A entries or wishlist items.

#### Scenario: Step run twice
- **WHEN** a step completes and is then run again
- **THEN** the second run reports no new records and the Tutor data is unchanged

#### Scenario: Interrupted batch
- **WHEN** a batch stops part-way (timeout or fatal error) and the user resumes
- **THEN** records finished before the stop are not migrated again and the remaining ones are

### Requirement: One failed record does not stop the migration
A failure in one course, enrollment, attempt, order or review SHALL be recorded with the Masteriyo ID and title and SHALL NOT abort the batch. The failed record SHALL be marked so the queue moves on, and SHALL remain retryable without duplicating what was already written.

#### Scenario: One broken course in a batch
- **WHEN** one course in a batch throws an error during migration
- **THEN** the other courses in the batch migrate, the error report lists the broken course's ID, title and reason, and the step still finishes

### Requirement: Masteriyo data is preserved
The migration SHALL NOT delete or empty Masteriyo's tables, comments, orders, earnings, withdrawals or meta. The only change to Masteriyo rows SHALL be converting a course, section, lesson or quiz post in place into the Tutor post that replaces it, keeping its ID, status, author, dates and order.

#### Scenario: After a full migration
- **WHEN** every step has completed
- **THEN** `masteriyo_user_items`, `masteriyo_user_activities`, `masteriyo_quiz_attempts`, `masteriyo_order_items`, `mto-order`, `mto-earning`, `mto-withdraw` and `mto-wishlist-item` posts and Masteriyo comments still hold every row they held before

#### Scenario: Draft content
- **WHEN** a Masteriyo course, lesson or quiz is a draft or private
- **THEN** its Tutor counterpart keeps the same status

### Requirement: Unsupported data is reported
Data that Tutor cannot represent SHALL be listed in the step's report with the affected Masteriyo record, and SHALL never be dropped without a report entry.

#### Scenario: Live lesson
- **WHEN** a course contains a Google Meet or live-stream lesson
- **THEN** the report names the lesson and states that live sessions are not migrated

### Requirement: Masteriyo Pro data is out of scope
The migration SHALL cover only data that the free Masteriyo plugin and its bundled add-ons create. Data that only Masteriyo Pro creates (coupons, partial refunds, recurring courses and subscriptions, course bundles, assignments, fill-in-the-blanks, audio and video questions, date or days content drip, additional course instructors, Zoom meetings) SHALL NOT be migrated, and SHALL be counted in the report when found so the owner knows it was left behind.

#### Scenario: Site once ran Masteriyo Pro
- **WHEN** the site has `mto-coupon` posts and a course with the recurring access mode
- **THEN** no Tutor coupon or subscription is created, the recurring course is reported, and the report counts the coupons as Masteriyo Pro data that was not migrated

### Requirement: History is recorded once per run
A finished run SHALL add exactly one entry to the migration history with vendor `masteriyo`, and the Masteriyo history handler SHALL ignore requests for other vendors.

#### Scenario: Run completes
- **WHEN** the last step reports no more work
- **THEN** the history list shows one new Masteriyo entry

### Requirement: Masteriyo instructors become Tutor instructors on login
After a Masteriyo migration is recorded in history, a user with the `masteriyo_instructor` role who logs in SHALL be made an approved Tutor instructor if they are not one already.

#### Scenario: Instructor logs in after migration
- **WHEN** a Masteriyo instructor who was not converted during the run logs in after the migration
- **THEN** the user has the Tutor instructor role and an approved instructor status
