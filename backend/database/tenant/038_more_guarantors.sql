-- One guarantor is enough when they cover the loan; the office can then ask for more on a loan.
-- guarantors_required: how many guarantors the office asked for (NULL: just enough to cover it)
ALTER TABLE loans
  ADD COLUMN guarantors_required TINYINT UNSIGNED NULL AFTER self_cover,
  ADD COLUMN guarantors_note VARCHAR(255) NULL AFTER guarantors_required;
