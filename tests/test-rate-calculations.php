<?php
require __DIR__ . '/../includes/rate-calculations.php';

$failures = 0;
function check($label, $actual, $expected) {
  global $failures;
  $ok = abs((float)$actual - (float)$expected) < 0.0001;
  if (!$ok) { $failures++; echo "FAIL: $label — expected $expected, got $actual\n"; }
  else { echo "PASS: $label\n"; }
}

// volumetric weight: (L*W*H)/divisor
check('vol 10x10x10/5000', wc_postnet_delivery_calc_volumetric_weight(10,10,10,5000), 0.2);
check('vol zero dim -> 0', wc_postnet_delivery_calc_volumetric_weight(0,10,10,5000), 0.0);
check('vol zero divisor -> 0', wc_postnet_delivery_calc_volumetric_weight(10,10,10,0), 0.0);

// chargeable weight: per-item max(actual,vol) then *qty, summed
$items = [
  ['actual' => 1.0, 'volumetric' => 2.0, 'qty' => 3], // 2*3 = 6
  ['actual' => 5.0, 'volumetric' => 1.0, 'qty' => 1], // 5*1 = 5
];
check('chargeable per-item-max-sum', wc_postnet_delivery_calc_chargeable_weight($items), 11.0);
check('chargeable empty -> 0', wc_postnet_delivery_calc_chargeable_weight([]), 0.0);

// tiered rate: base + ceil(max(0, weight-included)) * per_kg
check('tier under threshold', wc_postnet_delivery_calc_tiered_rate(3, 50, 5, 10), 50.0);
check('tier at threshold', wc_postnet_delivery_calc_tiered_rate(5, 50, 5, 10), 50.0);
check('tier 0.2 over rounds up', wc_postnet_delivery_calc_tiered_rate(5.2, 50, 5, 10), 60.0);
check('tier 2kg over', wc_postnet_delivery_calc_tiered_rate(7, 50, 5, 10), 70.0);

// free delivery: subtotal must reach a threshold above 0
check('free at threshold', wc_postnet_delivery_calc_is_free(500, 500) ? 1 : 0, 1);
check('free over threshold', wc_postnet_delivery_calc_is_free(500.01, 500) ? 1 : 0, 1);
check('not free under threshold', wc_postnet_delivery_calc_is_free(499.99, 500) ? 1 : 0, 0);
check('blank threshold never free', wc_postnet_delivery_calc_is_free(9999, '') ? 1 : 0, 0);
check('zero threshold never free', wc_postnet_delivery_calc_is_free(9999, 0) ? 1 : 0, 0);
check('negative threshold never free', wc_postnet_delivery_calc_is_free(9999, -5) ? 1 : 0, 0);

// free thresholds per service, with migration from the single legacy threshold
$services = ['postnet_to_postnet', 'regional_centre_express', 'regional_centre_economy', 'main_centre_express', 'main_centre_economy'];
function check_same($label, $actual, $expected) {
  global $failures;
  if ($actual === $expected) { echo "PASS: $label\n"; }
  else { $failures++; echo "FAIL: $label — expected " . var_export($expected, true) . ", got " . var_export($actual, true) . "\n"; }
}
check_same('legacy threshold maps to Express only',
  wc_postnet_delivery_calc_free_thresholds($services, null, '750'),
  ['postnet_to_postnet' => '', 'regional_centre_express' => 750.0, 'regional_centre_economy' => '', 'main_centre_express' => 750.0, 'main_centre_economy' => '']);
check_same('no legacy threshold -> none free',
  wc_postnet_delivery_calc_free_thresholds($services, null, ''),
  array_fill_keys($services, ''));
check_same('saved thresholds win over legacy',
  wc_postnet_delivery_calc_free_thresholds($services, ['postnet_to_postnet' => '600'], '750'),
  ['postnet_to_postnet' => 600.0, 'regional_centre_express' => '', 'regional_centre_economy' => '', 'main_centre_express' => '', 'main_centre_economy' => '']);
check_same('saved empty array means none free',
  wc_postnet_delivery_calc_free_thresholds($services, [], '750'),
  array_fill_keys($services, ''));
check_same('saved zero and negative become blank',
  wc_postnet_delivery_calc_free_thresholds(['a', 'b'], ['a' => 0, 'b' => -10], 0),
  ['a' => '', 'b' => '']);

echo $failures === 0 ? "\nALL PASS\n" : "\n$failures FAILURE(S)\n";
exit($failures === 0 ? 0 : 1);
