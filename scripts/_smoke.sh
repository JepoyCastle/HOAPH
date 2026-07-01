cd /var/www/hoaph-app
for t in tests/test_workflows.php tests/test_workflow_integration.php tests/test_bank_imports.php tests/test_dashboard_widgets.php tests/test_pwa.php tests/test_payment_term_reminders.php tests/test_car_sticker_variants_integration.php tests/test_owners.php tests/test_stickers.php tests/test_payments.php tests/test_setup_wizard.php; do
  echo "=== $t ==="
  php "$t" 2>&1 | grep -E "Results:|RESULTS:|Tests passed:|FAIL|Fatal" | head -3
done
