HOA Billing & Automation Technical Spec
This document outlines the logic, generation cycles, and configurable variables for a Philippinestandard HOA Management System.
1. System Constants & Configurables (Global Settings)
The following variables must be configurable per subdivision to ensure the system is "multitenant" ready:
Billing Frequency: Default Monthly .
Assessment Rate Type: Fixed Amount or Per Sqm .
Late Fee Logic: * Type : Fixed Flat Fee vs. Percentage (%).
Compounding : Simple vs. Compound Interest.
Due Date Offset: Number of days from invoice generation (Standard is 15 ).
Penalty Trigger Date: Day of the month to apply penalties (Standard is 1st of the
following month).
Reserve Fund Split: Percentage of dues automatically allocated to the Reserve Fund (e.g.,
10% ).
2. The Billing Generation Engine
The core "Cron Job" or Scheduled Task should follow this flow:
A. Generation Phase (1st of the Month)
1. Iterate Property Registry: Scan all properties with status Active .
2. Calculate Base Dues:
Total = PropertyArea * RatePerSqm
3. Apply Recurring Charges: Add fixed monthly fees (e.g., Garbage Fee, Security Fee).
4. Balance Forwarding: Fetch the previous month's EndingBalance .
5. Generate Invoice: Create a unique StatementOfAccount (SOA) ID and timestamp.
6. Dispatch notifications: Push notifications via App/Email/SMS.
B. The Pro-Rating Formula
Used when a property becomes Active mid-month:
ProRatedDues = (MonthlyDues / TotalDaysInMonth) *
RemainingDaysIncludingStartDay
3. Penalty & Interest Logic
To avoid legal disputes, penalties should be calculated on the Principal Amount only (unless
compounding is explicitly enabled in the settings).
Automation Rule: On the PenaltyTriggerDate (usually 1st of the next month), the
system checks for CurrentBalance > 0 .
Formula: NewPenalty = OverduePrincipal * MonthlyPenaltyRate .
Application: Penalties are added as a new line item in the ledger, not hidden in the total.
4. Construction & Maintenance Workflow
Automation for temporary billing states:
Construction Bond (Escrow):
Stored as a RefundableDeposit (Liability in the ledger).
Linked to a ProjectStatus (Ongoing / Completed / For Refund).
Monitoring Fees:
A recurring line-item added to the Monthly SOA only if ProjectStatus == Ongoing .
Automatically stops appearing once status changes to Completed .
5. Collection & Delinquency Automation
The system should automatically update MemberStatus based on the ledger:
Good Standing: CurrentArrears == 0 .
Overdue: 0 < CurrentArrears < (MonthlyDues * 3) .
Delinquent (The 3-Month Rule): * Triggered when TotalUnpaidDues >= (MonthlyDues *
3) .
System Event: Webhook to RFID gate system to disable tags; Restricted access to
amenity booking in the app.
6. Payment Reconciliation Logic
When a payment is received, the system must apply the amount in the following priority order
(Standard Accounting Practice):
1. Prior Penalties/Interest (Clear the oldest debt first).
2. Prior Arrears (Principal).
3. Current Month Charges.
4. Advance Deposits (Overpayments stored for future months).
7. Ledger Structure Requirements
Every transaction must be immutable. No "editing" a balance; only "adjustments" with a reason
code.
Fields: TransactionID , PropertyID , Timestamp , Category
(Dues/Penalty/Bond/Adjustment), Amount , BalanceAfter , AdminID .
8. Configurable Fee Table (Per Subdivision)
Code Fee Name Type Billing Mode
ASSOC Association Dues Variable (sqm) Recurring (Monthly)
GARB Garbage Collection Fixed Recurring (Monthly)
BOND Construction Bond Fixed One-time (Escrow)
MONI Construction Monitoring Fixed Recurring (Conditional)