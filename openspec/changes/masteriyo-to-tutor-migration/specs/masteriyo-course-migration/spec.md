# Spec Delta

## Purpose

Defines how Masteriyo courses, their curriculum, lessons, quizzes, questions, pricing, taxonomies, instructors and announcements become Tutor LMS content that behaves the same for students and instructors.

## ADDED Requirements

### Requirement: Courses become Tutor courses with the same identity
Each Masteriyo course SHALL become a Tutor course with the same post ID, title, slug, content, excerpt, author, status, dates and featured image.

#### Scenario: Published course
- **WHEN** a published Masteriyo course is migrated
- **THEN** a published Tutor course with the same ID, title, slug, author and thumbnail appears in Tutor's course list

#### Scenario: Course with no sections
- **WHEN** a Masteriyo course has no sections or items
- **THEN** it becomes a Tutor course with an empty curriculum and is reported as migrated

### Requirement: Featured courses stay featured
A course with Masteriyo's `featured` visibility term SHALL be a featured Tutor course.

#### Scenario: Featured course
- **WHEN** a course is marked featured in Masteriyo
- **THEN** the Tutor course is featured and appears in Tutor's featured course list

### Requirement: Course settings carry over
Course settings SHALL map to their Tutor equivalents: duration in minutes to hours and minutes, highlights to benefits, featured video by source to the course intro video, enrollment limit to maximum students, enrollment expiration to enrollment expiry in days, enrollment open and close dates to Tutor's enrollment period, and the difficulty term to the Tutor course level.

#### Scenario: Duration and level
- **WHEN** a course has a duration of 135 minutes and the difficulty "Intermediate"
- **THEN** the Tutor course shows a duration of 2 hours 15 minutes and the level Intermediate

#### Scenario: Unknown difficulty
- **WHEN** a course uses a custom difficulty term with no Tutor level of the same meaning
- **THEN** the course gets the "All levels" level and the report names the course and the term

### Requirement: Settings without a Tutor equivalent are reported
Course settings Tutor cannot represent (cohort mode, course start and end dates, quiz grading policy, fake enrolled count, badge, welcome message, custom fields, curriculum visibility, review-after-completion) SHALL be listed per course in the report when set.

#### Scenario: Cohort course
- **WHEN** a course has cohort mode on with a start date
- **THEN** the course migrates and the report names the course, cohort mode and the start date

### Requirement: Categories and tags carry over
Masteriyo `course_cat` terms SHALL become Tutor course categories and `course_tag` terms Tutor course tags, keeping names, slugs, descriptions and parent hierarchy, and reusing an existing Tutor term with the same slug instead of creating a duplicate.

#### Scenario: Nested categories
- **WHEN** a course is in a child category whose parent is also a Masteriyo category
- **THEN** the Tutor course is in the same child category and the parent relationship exists in Tutor

### Requirement: Access mode and price carry over
A course's access mode SHALL decide its Tutor pricing: open becomes a free public course, need-registration a free course, one-time a paid course with its regular and sale price, and closed a course whose enrollment period ends at the migration date, so enrolled students keep access and nobody new can enroll.

#### Scenario: Paid course on sale
- **WHEN** a one-time course has a regular price of 100 and an active sale price of 80 under Tutor native monetization
- **THEN** the Tutor course is paid with price 100 and sale price 80

#### Scenario: Scheduled sale
- **WHEN** a course's sale has a start date in the future or an end date in the past
- **THEN** the Tutor course gets no sale price and the report names the course and the sale dates

#### Scenario: Closed course
- **WHEN** a course with the closed access mode has 12 enrolled students
- **THEN** the 12 students can still open the Tutor course and the course does not accept new enrollments

#### Scenario: Recurring course left by Masteriyo Pro
- **WHEN** a course still has the recurring access mode from a former Masteriyo Pro install
- **THEN** the course is migrated as a paid one-time course at its regular price and the report says its billing period, a Masteriyo Pro feature, was not migrated

#### Scenario: Course sold through WooCommerce
- **WHEN** a course has a linked WooCommerce product and Tutor monetizes through WooCommerce
- **THEN** the Tutor course is paid and linked to the same WooCommerce product, which is marked as a Tutor product

### Requirement: Sequential flow becomes content drip when available
A course whose Masteriyo flow is sequential SHALL have Tutor Pro's content drip set to unlock items in order when the content drip add-on is active; otherwise the course SHALL be migrated with free navigation and reported.

#### Scenario: Sequential course without Tutor Pro
- **WHEN** a sequential course is migrated and Tutor Pro's content drip add-on is not active
- **THEN** every lesson of the Tutor course can be opened in any order and the report names the course

### Requirement: Sections become topics in order
Each Masteriyo section SHALL become one Tutor topic of the same course, with the section's title, description and order. Lessons and quizzes SHALL be placed in the topic of their section, keeping their mixed order, and each lesson SHALL record its course the way Tutor looks it up (`_tutor_course_id_for_lesson`).

#### Scenario: Lesson opened from outside the course page
- **WHEN** a student opens a migrated lesson by its own URL
- **THEN** Tutor shows it inside its course, with the course's curriculum and enrollment check

#### Scenario: Section with lessons and a quiz
- **WHEN** a section holds lesson A, lesson B and then a quiz
- **THEN** the Tutor topic lists lesson A, lesson B and the quiz in that order

### Requirement: Lessons keep content, media and preview
Each lesson SHALL keep its content and status. Video SHALL be migrated by source (self-hosted attachment, YouTube, Vimeo, external URL, embed code, and Bunny.net when Tutor's Bunny.net integration is active) with its playback time; a lesson without video SHALL stay a text lesson. Preview SHALL carry over, and download materials, lesson PDFs and a lesson's audio file SHALL become Tutor lesson attachments. H5P shortcodes in the content SHALL be kept as they are.

#### Scenario: Self-hosted video lesson
- **WHEN** a lesson has a self-hosted video stored as a media attachment
- **THEN** the Tutor lesson plays the same attachment as an HTML5 video

#### Scenario: Text lesson
- **WHEN** a lesson has no video source URL
- **THEN** the Tutor lesson has no video and shows as a text lesson

#### Scenario: Audio lesson
- **WHEN** a lesson has an uploaded audio file
- **THEN** the Tutor lesson keeps its text content and lists the audio file as an attachment, and the report notes that Tutor has no audio player for it

#### Scenario: Bunny.net video without the integration
- **WHEN** a lesson uses a Bunny.net video and Tutor's Bunny.net integration is not active
- **THEN** the lesson's text migrates without a video and the report names the lesson and the video URL

#### Scenario: Live, Google Meet or SCORM lesson
- **WHEN** a lesson is a live stream, a Google Meet session or a SCORM package
- **THEN** the lesson's text content is migrated and the report names the lesson and the content that was not migrated

### Requirement: Quiz settings carry over
Each quiz SHALL become a Tutor quiz in its topic with the same title, content and status. The pass mark SHALL become a passing grade percentage (converting a points pass mark against the full mark), the duration a time limit in minutes, allowed attempts the attempt limit (0 meaning unlimited), and question randomization and answer reveal their Tutor settings.

#### Scenario: Points pass mark
- **WHEN** a quiz has a full mark of 6 and a pass mark of 4 points
- **THEN** the Tutor quiz requires 67 percent to pass

#### Scenario: Unlimited attempts
- **WHEN** a quiz allows 0 attempts in Masteriyo
- **THEN** the Tutor quiz allows unlimited attempts

### Requirement: Questions keep their type, answers and feedback
Each question SHALL become a Tutor question in its quiz with its title, description, points, answer-required flag and answer order. The free question types (true-false, single-choice, multiple-choice, sortable, text matching and text-answer) SHALL map to their Tutor types; answer explanation and positive/negative feedback SHALL be kept as the question's explanation.

#### Scenario: Multiple choice
- **WHEN** a multiple-choice question has four answers, two of them correct
- **THEN** the Tutor question is multiple choice with the same four answers in order and the same two marked correct

#### Scenario: Text answer
- **WHEN** a question is of type text-answer
- **THEN** it becomes a Tutor open-ended question that is graded manually

#### Scenario: Sortable
- **WHEN** a sortable question lists its items in the correct order
- **THEN** the Tutor ordering question has the same items in the same correct order

### Requirement: Unsupported questions are skipped and reported
Image-to-image matching questions, questions of a Masteriyo Pro type (fill-in-the-blanks, audio, video), and any question whose stored answers cannot be read SHALL be skipped and reported with the quiz and question. A quiz left with no questions SHALL still be migrated and reported.

#### Scenario: Image-to-image matching
- **WHEN** a quiz contains an image-to-image matching question
- **THEN** the other questions migrate and the report names the skipped question

### Requirement: Shared questions are copied into each quiz
A question linked to several quizzes through Masteriyo's question bank SHALL appear in every one of those Tutor quizzes, in each quiz's own order.

#### Scenario: Question in two quizzes
- **WHEN** one question bank question is used in quiz A at position 2 and quiz B at position 5
- **THEN** Tutor quiz A has the question at position 2 and quiz B has its own copy at position 5

### Requirement: Instructors become approved Tutor instructors
Users with the Masteriyo instructor role, and every course author, SHALL become Tutor instructors with the same approval state (approved or pending application), and each SHALL be linked to the courses they author once.

#### Scenario: Pending instructor application
- **WHEN** a user applied to be a Masteriyo instructor and was not yet approved
- **THEN** the user is a Tutor instructor with a pending status

### Requirement: Course announcements carry over
Masteriyo course announcements SHALL become Tutor announcements on the same course with their title, content, author and date.

#### Scenario: Announcement on a migrated course
- **WHEN** a course has two announcements
- **THEN** the Tutor course shows the same two announcements with their original dates

### Requirement: Masteriyo markup is removed from content
Masteriyo blocks (such as `masteriyo/login-link`) and Masteriyo shortcodes (such as `[masteriyo_courses]`) in course, lesson and quiz content SHALL be removed after anything they carry has been migrated, and each removal SHALL be reported with the post. H5P shortcodes and other plugins' markup SHALL be kept.

#### Scenario: Lesson with a Masteriyo shortcode
- **WHEN** a lesson's content contains `[masteriyo_courses]` between two paragraphs
- **THEN** the Tutor lesson shows both paragraphs without the shortcode text, and the report names the lesson and the removed shortcode

### Requirement: Instructor profiles carry over
A migrated instructor's Masteriyo profile picture, biography, Facebook URL and website URL SHALL become their Tutor profile photo, bio, Facebook and website fields, without overwriting a Tutor value that is already set.

#### Scenario: Instructor with a profile picture and bio
- **WHEN** an instructor has a Masteriyo profile picture and biography
- **THEN** the instructor's Tutor profile page shows the same picture and biography

### Requirement: Masteriyo managers are reported
Users with the `masteriyo_manager` role SHALL keep their WordPress account and other roles, and SHALL be listed in the report, because Tutor has no manager role.

#### Scenario: Manager account
- **WHEN** a user has only the Masteriyo manager role
- **THEN** the user is not given a Tutor role and the report lists the user as a Masteriyo manager
