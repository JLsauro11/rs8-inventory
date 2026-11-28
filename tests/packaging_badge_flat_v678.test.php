<?php
declare(strict_types=1);
$root=dirname(__DIR__);
$css=(string)file_get_contents($root.'/assets/three_conditions_v677.css');
$layout=(string)file_get_contents($root.'/app/layout.php');
$pass = (bool)preg_match('/\.pill\.rs8-packaging-badge\s*\{([^}]+)\}/', $css, $matches);
if (!$pass) throw new RuntimeException('Packaging badge style not found');
$style = $matches[1];
foreach (['background:#ffe066!important','color:#604800!important','border:0!important'] as $piece) {
  if (!str_contains($style,$piece)) throw new RuntimeException('Expected flat yellow style missing: '.$piece);
}
if (str_contains($style,'border:1px') || str_contains($style,'box-shadow:')) throw new RuntimeException('Unexpected packaging badge border/shadow');
if (!str_contains($layout,'assets/three_conditions_v677.css?v=6.78')) throw new RuntimeException('Cache-busting CSS version not updated');
// Buttons are interactive controls and deliberately retain their existing borders.
if (!str_contains($css,'.rs8-quality-chip.is-for_packaging')) throw new RuntimeException('Quality control style lost');
echo "PASS: yellow packaging label is borderless; interactive controls unchanged; CSS cache version updated.\n";
