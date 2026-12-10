<?php
require __DIR__ . '/../includes/shipment-helpers.php';

$failures = 0;
function check($label, $actual, $expected) {
  global $failures;
  $ok = is_float($expected) ? abs((float)$actual - $expected) < 0.0001 : $actual === $expected;
  if (!$ok) { $failures++; echo "FAIL: $label — expected " . var_export($expected, true) . ", got " . var_export($actual, true) . "\n"; }
  else { echo "PASS: $label\n"; }
}

// references and ids
check('return reference', wc_postnet_delivery_shipment_reference('1042', 'return', 1), '1042-RET1');
check('replacement reference', wc_postnet_delivery_shipment_reference(1042, 'replacement', 3), '1042-REP3');
check('reference index floor', wc_postnet_delivery_shipment_reference('X', 'return', 0), 'X-RET1');
check('return id', wc_postnet_delivery_shipment_id('return', 2), 'ret-2');
check('replacement id', wc_postnet_delivery_shipment_id('replacement', 1), 'rep-1');

// next index uses the highest existing index of that type
$existing = array(
  array('type' => 'return', 'index' => 1),
  array('type' => 'return', 'index' => 3),
  array('type' => 'replacement', 'index' => 1),
);
check('next return index', wc_postnet_delivery_next_shipment_index($existing, 'return'), 4);
check('next replacement index', wc_postnet_delivery_next_shipment_index($existing, 'replacement'), 2);
check('next index on empty', wc_postnet_delivery_next_shipment_index(array(), 'return'), 1);

// reasons
check('faulty -> seller', wc_postnet_delivery_reason_default_payer('faulty'), 'seller');
check('incorrect_item -> seller', wc_postnet_delivery_reason_default_payer('incorrect_item'), 'seller');
check('changed_mind -> customer', wc_postnet_delivery_reason_default_payer('changed_mind'), 'customer');
check('unknown -> customer', wc_postnet_delivery_reason_default_payer('nope'), 'customer');

// default pickup mirrors the API rule
$morning = mktime(9, 30, 0, 10, 1, 2026);
$afternoon = mktime(15, 0, 0, 10, 1, 2026);
check('morning pickup today', wc_postnet_delivery_default_pickup($morning), array('date' => '2026-10-01', 'ready_time' => '14:00'));
check('afternoon pickup tomorrow', wc_postnet_delivery_default_pickup($afternoon), array('date' => '2026-10-02', 'ready_time' => '11:00'));
check('14:00 exactly is next day', wc_postnet_delivery_default_pickup(mktime(14, 0, 0, 10, 1, 2026))['date'], '2026-10-02');

// API error formatting
$errors = json_decode('{"receiver_postal_code":"This field is required","order_items[0]":{"qty":"must be an integer"},"Waybill Creation":"Invalid destination"}');
check('format nested errors', wc_postnet_delivery_format_api_errors($errors), 'receiver_postal_code: This field is required; order_items[0].qty: must be an integer; Waybill Creation: Invalid destination');
check('format string error', wc_postnet_delivery_format_api_errors('boom'), 'boom');
check('format array errors', wc_postnet_delivery_format_api_errors(array('Collection Booking' => 'No slots')), 'Collection Booking: No slots');
check('format empty', wc_postnet_delivery_format_api_errors(null), '');

// prorating
check('prorate half', wc_postnet_delivery_prorate(100.0, 4, 2), 50.0);
check('prorate all', wc_postnet_delivery_prorate(99.99, 3, 3), 99.99);
check('prorate over', wc_postnet_delivery_prorate(99.99, 3, 5), 99.99);
check('prorate none', wc_postnet_delivery_prorate(99.99, 3, 0), 0.0);
check('prorate rounding', wc_postnet_delivery_prorate(10.0, 3, 1), 3.33);

// provinces
check('GP name', wc_postnet_delivery_za_province_name('GP'), 'Gauteng');
check('kzn lowercase', wc_postnet_delivery_za_province_name('kzn'), 'KwaZulu-Natal');
check('unknown passthrough', wc_postnet_delivery_za_province_name('Gauteng'), 'GAUTENG' === 'x' ? '' : 'GAUTENG');
check('empty', wc_postnet_delivery_za_province_name(''), '');

// door service keys
check('main express', wc_postnet_delivery_door_service_key(true, 'express'), 'main_centre_express');
check('regional economy', wc_postnet_delivery_door_service_key(false, 'economy'), 'regional_centre_economy');
check('unknown level -> economy', wc_postnet_delivery_door_service_key(true, 'fast'), 'main_centre_economy');

// outbound waybill receiver names
check('no company -> person', wc_postnet_delivery_waybill_receiver_names('', 'Jane Smith', 'Jane'), array('name' => 'Jane Smith', 'contact_person' => 'Jane'));
check('blank company -> person', wc_postnet_delivery_waybill_receiver_names('  ', 'Jane Smith', 'Jane'), array('name' => 'Jane Smith', 'contact_person' => 'Jane'));
check('company -> company, full name contact', wc_postnet_delivery_waybill_receiver_names(' Acme (Pty) Ltd ', 'Jane Smith', 'Jane'), array('name' => 'Acme (Pty) Ltd', 'contact_person' => 'Jane Smith'));
check('company, no shipping name -> billing first name contact', wc_postnet_delivery_waybill_receiver_names('Acme', '', 'Jane'), array('name' => 'Acme', 'contact_person' => 'Jane'));

// special instructions from the customer's order note
check('note on door delivery', wc_postnet_delivery_waybill_special_instructions('Gate code 4321', 'main_centre_economy'), 'Gate code 4321');
check('note tidied to one line', wc_postnet_delivery_waybill_special_instructions("  Gate code 4321\r\n  ring   twice\t", 'regional_centre_express'), 'Gate code 4321 ring twice');
check('note tags stripped', wc_postnet_delivery_waybill_special_instructions('Leave with <b>security</b>', 'main_centre_express'), 'Leave with security');
check('note keeps accents', wc_postnet_delivery_waybill_special_instructions('Laat by die hek, Café ®', 'main_centre_economy'), 'Laat by die hek, Café ®');
check('no note on store collection', wc_postnet_delivery_waybill_special_instructions('Gate code 4321', 'postnet_to_postnet'), '');
check('blank note', wc_postnet_delivery_waybill_special_instructions("  \n ", 'main_centre_economy'), '');
check('invalid UTF-8 note kept', wc_postnet_delivery_waybill_special_instructions("Gate \xff 12", 'main_centre_economy'), "Gate \xff 12");
check('null note', wc_postnet_delivery_waybill_special_instructions(null, 'main_centre_economy'), '');

echo $failures ? "\n$failures FAILED\n" : "\nALL PASSED\n";
exit($failures ? 1 : 0);
