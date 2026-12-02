<?php

declare(strict_types=1);

use D3R\Standards\StaticAnalysis\XmlMetadata;

// Pure generator checks; no Composer or application loader is needed.
require dirname(__DIR__) . '/src/StaticAnalysis/XmlMetadata.php';
$root = sys_get_temp_dir() . '/d3r-xml-fixture-' . bin2hex(random_bytes(6));
mkdir($root);
file_put_contents($root . '/Model.php', '<?php namespace Fixture; class Product { public function native(): string { return "native"; } }');
file_put_contents($root . '/child.xml', '<fields><fieldset><field><dbname>title</dbname><type>Text</type></field><field><dbname>count</dbname><type>Text</type></field><field><dbname>count</dbname><type>Int</type></field><field><dbname>custom</dbname><type>Unknown</type></field><field><dbname>native</dbname><type>Text</type></field><field><dbname>enabled</dbname><type>False</type></field><field><dbname>bad-name</dbname><type>Text</type></field></fieldset></fields>');
file_put_contents($root . '/trait.xml', '<fields><field><dbname>trait_label</dbname><type>Text</type></field></fields>');
file_put_contents($root . '/parent.xml', '<fields><field><dbname>title</dbname><type>Int</type></field><field><dbname>parent_count</dbname><type>Int</type></field><field><dbname>custom</dbname><type>Text</type></field><field><dbname>enabled</dbname><type>Text</type></field></fields>');
$manifest = ['fieldClasses' => ['Text' => 'D3R_Model_Field_Text', 'Int' => 'D3R_Model_Field_Int'],
    'models' => [['class' => 'Fixture\Product', 'xmlSources' => ['child.xml', 'trait.xml', 'parent.xml'],
        'phpSources' => ['Model.php']]]];
$result = XmlMetadata::generate($manifest, $root);
$model = $result['inventory']['models']['Fixture\Product'];
$checks = [
    'child XML wins' => $model['supported']['title']['type'] === 'Text',
    'last field in one fieldset wins' => $model['supported']['count']['type'] === 'Int',
    'traits and parents contribute' => isset($model['supported']['trait_label'], $model['supported']['parent_count']),
    'unknown child blocks parent fallback' => isset($model['unsupported']['custom']) && !isset($model['supported']['custom']),
    'False fields follow skip behaviour' => isset($model['supported']['enabled']),
    'invalid identifier is unsupported' => isset($model['unsupported']['bad-name']),
    'native methods retain precedence' => !$model['supported']['native']['magicMethod'],
    'raw values stay conservative' => $result['inventory']['valueTypesInferred'] === false,
    'deterministic generation' => $result === XmlMetadata::generate($manifest, $root),
];
$original = file_get_contents($root . '/child.xml');
foreach (['malformed XML' => '<fields>', 'external entities' => '<!DOCTYPE fields [<!ENTITY x SYSTEM "file:///etc/passwd">]><fields/>'] as $case => $source) {
    file_put_contents($root . '/child.xml', $source);
    try {
        XmlMetadata::generate($manifest, $root);
        $checks[$case . ' rejected'] = false;
    } catch (RuntimeException $error) {
        $checks[$case . ' rejected'] = true;
    }
}
file_put_contents($root . '/child.xml', $original);
foreach ($checks as $case => $passed) {
    if (!$passed) {
        throw new RuntimeException('Metadata regression: ' . $case);
    }
}
echo 'PASS: ' . count($checks) . " metadata checks; fixture retained at " . $root . "\n";
