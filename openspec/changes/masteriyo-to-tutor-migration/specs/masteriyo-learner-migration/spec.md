# Spec Delta

## Purpose

Defines how Masteriyo students, enrollments, lesson and quiz progress, course completions, quiz attempts and wishlists become Tutor LMS learner records, so students keep their access and history.

## ADDED Requirements

### Requirement: Enrolled users become Tutor students
Every user with a Masteriyo enrollment, and every user with the Masteriyo student role, SHALL be a Tutor student, with the student date set from their earliest Masteriyo enrollment when one exists.

#### Scenario: Student with two enrollments
- **WHEN** a user enrolled in Masteriyo courses on 2025-03-01 and 2025-05-10
- **THEN** the user is a Tutor student whose student date is 2025-03-01

### Requirement: Enrollments keep their date and state
Each Masteriyo enrollment of a registered user in a migrated course SHALL become one Tutor enrollment with the original start date (stored in UTC by Masteriyo, shown in site time by Tutor). An active enrollment SHALL be completed in Tutor; an inactive one SHALL be cancelled. An enrollment made through a group course SHALL migrate as the member's own enrollment, and the group itself SHALL be reported.

#### Scenario: Active enrollment
- **WHEN** a student's Masteriyo enrollment is active and started 2025-04-02 10:00 UTC on a site in UTC+6
- **THEN** the Tutor enrollment is completed and dated 2025-04-02 16:00 site time

#### Scenario: Inactive enrollment
- **WHEN** a student's Masteriyo enrollment is inactive
- **THEN** the Tutor enrollment exists with a cancelled status and the student has no access

#### Scenario: Guest record
- **WHEN** an enrollment or progress row belongs to a guest session key instead of a user ID
- **THEN** no Tutor record is created and the report counts the skipped guest rows

### Requirement: Enrollments record how they were made
Each Tutor enrollment SHALL record how it was made (by order, by an administrator or by the student), and an enrollment that came from an order SHALL be linked to that Tutor order once the order is migrated.

#### Scenario: Enrollment from a purchase
- **WHEN** a student's Masteriyo enrollment came from order 512
- **THEN** after the orders step the Tutor enrollment is linked to the Tutor order migrated from order 512

### Requirement: Expired access stays expired
An enrollment whose Masteriyo end date has passed SHALL NOT give the student access in Tutor, and an end date in the future SHALL be kept as the Tutor enrollment expiry where Tutor supports it.

#### Scenario: Enrollment ended last month
- **WHEN** a Masteriyo enrollment ended before the migration date
- **THEN** the student cannot open the Tutor course's content

### Requirement: Lesson and quiz completion carry over
Each completed Masteriyo lesson SHALL be completed for the student in Tutor with its completion time. A lesson or quiz that was only started SHALL NOT be marked complete. A quiz's completion SHALL come from the student's migrated attempts, because Tutor keeps no separate quiz completion. Video resume positions SHALL NOT be migrated, because Tutor stores none.

#### Scenario: Video watched half-way
- **WHEN** a student stopped a lesson video at 4 minutes without completing the lesson
- **THEN** the Tutor lesson is not completed and its video starts from the beginning

#### Scenario: Partly finished course
- **WHEN** a student completed 3 of 5 lessons and started the 4th
- **THEN** Tutor shows 3 lessons completed and the 4th not completed

### Requirement: Course completion carries over
A course whose Masteriyo progress is completed SHALL be completed for the student in Tutor with the original completion date. A course in progress SHALL NOT be completed. When a student retook a course, only the progress Masteriyo still holds (the latest run) SHALL be migrated, because Masteriyo deletes the earlier run's progress.

#### Scenario: Completed course
- **WHEN** a student's Masteriyo course progress is completed on 2025-06-20
- **THEN** Tutor shows the course as completed for the student on 2025-06-20

### Requirement: Every submitted attempt becomes a Tutor attempt
Each ended or pending Masteriyo quiz attempt of a registered user SHALL become one Tutor quiz attempt with its start and end time (UTC in Masteriyo, site time in Tutor), total questions, answered questions, total and earned marks, and pass or fail result worked out from the quiz's passing grade. Retakes SHALL be kept as separate attempts. Attempts that were only started SHALL NOT be migrated as finished.

#### Scenario: Three retakes
- **WHEN** a student has three ended attempts on one quiz
- **THEN** Tutor shows three attempts for that quiz with their own scores and dates

#### Scenario: Started attempt
- **WHEN** an attempt is still in the started state
- **THEN** no Tutor attempt is created for it

### Requirement: Attempt answers carry over per question
Each attempt SHALL have one Tutor answer per question of the quiz: the student's chosen answers matched to the migrated Tutor answers by their text, the points awarded, and whether it was correct. Unanswered questions SHALL be recorded as incorrect. Both the old and the new Masteriyo answer formats SHALL be read; an attempt in the old format, which stores only the answer text, SHALL be graded against the question's correct answers.

#### Scenario: Single choice answered
- **WHEN** a student picked the answer "Fully public" and it was correct
- **THEN** the Tutor attempt answer points to the Tutor answer "Fully public", is correct and has the question's points

#### Scenario: Question left blank
- **WHEN** a student did not answer one question of the quiz
- **THEN** the Tutor attempt has an incorrect answer row with 0 points for that question

### Requirement: Manual grading state and instructor notes carry over
A text-answer response that was not reviewed SHALL be pending review in Tutor, and its attempt SHALL need review. A reviewed response SHALL keep its awarded points, and an instructor note SHALL be shown as the instructor's feedback on that answer.

#### Scenario: Pending text answer
- **WHEN** an attempt contains a text answer that the instructor has not reviewed
- **THEN** the Tutor attempt is marked as needing review and the answer is neither correct nor incorrect

#### Scenario: Reviewed with a note
- **WHEN** an instructor awarded 2 points and wrote "Good example" on a text answer
- **THEN** the Tutor attempt answer has 2 points and shows "Good example" as instructor feedback

### Requirement: Wishlists carry over
Each Masteriyo wishlist item of a registered user on a migrated course SHALL be in that user's Tutor wishlist once.

#### Scenario: Course in a student's wishlist
- **WHEN** a student added two migrated courses to their Masteriyo wishlist
- **THEN** both courses are in the student's Tutor wishlist, and a second run adds no duplicates

### Requirement: Student profiles carry over
A migrated student's Masteriyo profile picture and biography SHALL become their Tutor profile photo and bio, without overwriting a Tutor value that is already set.

#### Scenario: Student with a profile picture
- **WHEN** a student has a Masteriyo profile picture
- **THEN** the student's Tutor dashboard shows the same picture
