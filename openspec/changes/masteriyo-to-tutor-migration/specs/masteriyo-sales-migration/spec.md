# Spec Delta

## Purpose

Defines how Masteriyo orders, full refunds, earnings and withdrawals, WooCommerce-sold courses, course reviews and course Q&A become Tutor LMS sales and community records with the same amounts, dates and states.

## ADDED Requirements

### Requirement: Masteriyo orders become Tutor native orders
When Tutor uses native monetization, each Masteriyo order containing at least one migrated course SHALL become one Tutor order for the same customer, with one item per course, the original order date and paid date, the payment method and transaction ID, the billing address, its order notes as order history, and a note that the order came from Masteriyo.

#### Scenario: Completed order
- **WHEN** a completed Masteriyo order from 2025-02-14 bought one course for 49
- **THEN** Tutor shows a paid, completed order for the same customer dated 2025-02-14 with that course and a total of 49

#### Scenario: Order with no migrated course
- **WHEN** an order's only item is a deleted course or a Masteriyo Pro course bundle
- **THEN** no Tutor order is created and the report names the order and the reason

#### Scenario: Tutor monetized through WooCommerce
- **WHEN** Tutor uses WooCommerce monetization and the site has Masteriyo native orders
- **THEN** the orders step migrates no orders and tells the user to switch Tutor to native monetization to migrate them, while enrollments stay migrated

### Requirement: Payment methods use Tutor's names
Each Masteriyo payment method key SHALL be mapped to a readable payment method name on the Tutor order (`paypal` → PayPal, `stripe` → Stripe, `mollie` → Mollie, `lemon-squeezy` → Lemon Squeezy, `offline` → Tutor's manual payment), the same way the Sensei migration maps WooCommerce methods. An unknown key SHALL use Masteriyo's stored method title, or the key in title case when there is none.

#### Scenario: Offline payment
- **WHEN** a Masteriyo order was paid with the offline method
- **THEN** the Tutor order shows a manual payment, not the raw key `offline`

### Requirement: Order status maps to Tutor order and payment status
Every Masteriyo order status SHALL map to a Tutor order status and payment status: completed and processing to completed and paid; pending to incomplete and unpaid; on-hold to incomplete and pending; cancelled to cancelled and unpaid; failed to cancelled and failed; refunded to cancelled and refunded.

#### Scenario: Failed order
- **WHEN** a Masteriyo order failed at payment
- **THEN** the Tutor order is cancelled with a failed payment and gives no access

### Requirement: Amounts match what the customer paid
Each Tutor order SHALL show the course's regular price as the item price, a lower paid price as the sale price with the difference as a sale discount, the order's discount total as the discount, the tax, and a total equal to the Masteriyo order total, so that subtotal minus discounts equals the total. Because Masteriyo orders do not store the regular price, it SHALL be taken from the course's current regular price, and never be lower than the paid price.

#### Scenario: Sale price
- **WHEN** a course with regular price 100 was bought at sale price 80
- **THEN** the Tutor order shows subtotal 100, a sale discount of 20 and total 80

#### Scenario: Price raised after the sale
- **WHEN** a course bought for 80 now has a regular price of 120
- **THEN** the Tutor order shows subtotal 120, a sale discount of 40 and total 80, and the report notes that the regular price is the current one

### Requirement: Full refunds carry over
A Masteriyo order with the refunded status SHALL become a Tutor order refunded in full: refund amount equal to the order total and net payment 0.

#### Scenario: Refunded order
- **WHEN** an order of 80 has the status refunded
- **THEN** the Tutor order shows a refund of 80, a net payment of 0 and a refunded payment status

### Requirement: Orders link enrollments
A paid or refunded order SHALL be linked to the buyer's enrollment in each of its courses, and SHALL create a missing enrollment only when it is paid.

#### Scenario: Unpaid order
- **WHEN** a pending order is migrated
- **THEN** no enrollment is created for it

### Requirement: Earnings are copied as Masteriyo recorded them
Each Masteriyo earning record SHALL become one Tutor earning for the same instructor, course and migrated order, with the same order total, total after fees, instructor amount and rate, admin amount and rate, commission type and deductible fee, and the Tutor order status of its order. Tutor's commission settings SHALL NOT be applied to migrated orders, and a migrated order without a Masteriyo earning record SHALL get no earning.

#### Scenario: Instructor balance kept
- **WHEN** an instructor had 3 completed sales in Masteriyo with instructor amounts of 56, 56 and 70 and Tutor's commission rate differs from Masteriyo's
- **THEN** Tutor's earnings for that instructor are 56, 56 and 70 on the same orders

#### Scenario: Revenue sharing never used
- **WHEN** the site never enabled Masteriyo's revenue-sharing add-on and has paid orders
- **THEN** the orders migrate with no earnings, and the report says no earnings were recorded in Masteriyo

#### Scenario: Earning of a refunded order
- **WHEN** a Masteriyo earning belongs to an order that was later refunded
- **THEN** the Tutor earning has the refunded order's status and does not count toward the instructor's balance

### Requirement: Withdrawals carry over
Each Masteriyo withdrawal request SHALL become one Tutor withdrawal for the same instructor with the same amount, date and status (pending, approved or rejected). The withdrawal method SHALL be mapped by name to a Tutor withdrawal method with its fields; an unknown method SHALL keep only its name. Every migrated method field SHALL be sanitized as text.

#### Scenario: Balance after migration
- **WHEN** an instructor earned 182 in completed sales and has an approved withdrawal of 100 and a rejected one of 50
- **THEN** Tutor shows the instructor an available balance of 82

#### Scenario: PayPal withdrawal
- **WHEN** a pending withdrawal used PayPal with an email address
- **THEN** the Tutor withdrawal is pending with the PayPal method and the same email address

### Requirement: Payout details and rejection reasons are handled
Each instructor's saved payout method SHALL become their saved Tutor withdrawal method when the method maps. A withdrawal's rejection reason SHALL be listed in the report, because Tutor has no field for it.

#### Scenario: Rejected withdrawal with a reason
- **WHEN** a withdrawal was rejected with the reason "Wrong PayPal email"
- **THEN** the Tutor withdrawal is rejected and the report lists the instructor, the amount and the reason

### Requirement: Guest and foreign-currency orders are handled explicitly
An order with no customer account SHALL be kept as sales history with no enrollment. An order in a currency other than the store's base currency (multiple-currency add-on) SHALL use Masteriyo's recorded base-currency amount when present, and SHALL otherwise be reported and skipped.

#### Scenario: Order in another currency without a conversion
- **WHEN** an order was paid in EUR on a USD store and has no recorded USD total
- **THEN** no Tutor order is created and the report names the order and its currency

### Requirement: WooCommerce-sold courses keep their sales
For a course sold through Masteriyo's WooCommerce integration, the existing WooCommerce product and orders SHALL stay unchanged and SHALL be linked to the Tutor course, so that existing customers keep access and Tutor's WooCommerce-to-native sales migration can process those orders later.

#### Scenario: Course with a WooCommerce product
- **WHEN** a migrated course is linked to WooCommerce product 812
- **THEN** the Tutor course is linked to product 812 and every WooCommerce order of product 812 is unchanged

### Requirement: Course reviews carry over
Each Masteriyo course review SHALL become a Tutor course review by the same user on the same course with the same rating, text, title, date and approval state. Replies to reviews SHALL be reported because Tutor reviews have no replies.

#### Scenario: Approved 4-star review
- **WHEN** a student left an approved 4-star review on a course
- **THEN** the Tutor course shows the same 4-star review from that student and its rating average includes it

### Requirement: Course Q&A carries over as threads
Each Masteriyo course question SHALL become a Tutor Q&A question on the same course by the same user and date, and its replies SHALL become answers in the same thread and order.

#### Scenario: Question with two answers
- **WHEN** a student asked a question and the instructor and another student replied
- **THEN** the Tutor course Q&A shows the question with both replies in their original order

### Requirement: Buyers' billing details carry over
Each user with Masteriyo billing details SHALL have one Tutor customer record with the same name, email, phone, address, city, state, postcode and country, so Tutor's checkout fills them in. An existing Tutor customer record SHALL NOT be overwritten.

#### Scenario: Returning buyer
- **WHEN** a student with Masteriyo billing details opens Tutor's checkout for a new course after the migration
- **THEN** the billing form is filled with the student's Masteriyo billing details
