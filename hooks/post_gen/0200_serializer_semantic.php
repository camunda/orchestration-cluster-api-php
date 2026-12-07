<?php

/**
 * Post-gen hook 0200 — teach the generated ObjectSerializer about semantic value objects.
 *
 * Once models are retyped (hook 0300) so that identifier properties hold semantic value
 * objects, the (de)serialization layer must round-trip them:
 *   - serialization: a SemanticKey collapses to its underlying string.
 *   - deserialization: a string is lifted into the target SemanticKey (with validation).
 */

declare(strict_types=1);

return static function (array $ctx): void {
    $file = $ctx['out_dir'] . '/src/ObjectSerializer.php';
    if (!is_file($file)) {
        fwrite(STDERR, "  [serializer] ObjectSerializer.php not found — skipping\n");
        return;
    }
    $src = (string) file_get_contents($file);

    // --- serialization: SemanticKey -> string ------------------------------------
    $enumSerialize = "        if (\$data instanceof \\BackedEnum) {\n"
        . "            return \$data->value;\n"
        . "        }\n";
    $semanticSerialize = $enumSerialize
        . "\n        if (\$data instanceof \\Camunda\\Orchestration\\Semantic\\SemanticKey) {\n"
        . "            return \$data->value();\n"
        . "        }\n";
    if (!str_contains($src, 'instanceof \\Camunda\\Orchestration\\Semantic\\SemanticKey')) {
        $src = str_replace_once($src, $enumSerialize, $semanticSerialize, 'serialize branch');
    }

    // --- deserialization: string -> SemanticKey ----------------------------------
    $enumDeserialize = "        if (is_subclass_of(\$class, '\\BackedEnum')) {";
    $semanticDeserialize = "        if (is_subclass_of(\$class, '\\Camunda\\Orchestration\\Semantic\\SemanticKey')) {\n"
        . "            return new \$class(is_string(\$data) ? \$data : (string) \$data);\n"
        . "        }\n\n"
        . $enumDeserialize;
    if (!str_contains($src, "is_subclass_of(\$class, '\\Camunda\\Orchestration\\Semantic\\SemanticKey')")) {
        $src = str_replace_once($src, $enumDeserialize, $semanticDeserialize, 'deserialize branch');
    }

    // --- date-time precision: keep milliseconds ---------------------------------
    // The generator defaults to DateTimeInterface::ATOM, which drops fractional
    // seconds (2024-07-28T15:51:28.071Z would be sent as ...28+00:00, i.e. .000).
    // Every other Camunda SDK sends millisecond precision, so use RFC 3339 with ms.
    $atomFormat = 'private static string $dateTimeFormat = DateTimeInterface::ATOM;';
    $msFormat = 'private static string $dateTimeFormat = DateTimeInterface::RFC3339_EXTENDED;';
    if (!str_contains($src, $msFormat)) {
        $src = str_replace_once($src, $atomFormat, $msFormat, 'date-time format');
    }

    file_put_contents($file, $src);
    fwrite(STDOUT, "  [serializer] patched ObjectSerializer for semantic value objects\n");
};

function str_replace_once(string $haystack, string $needle, string $replace, string $what): string
{
    $pos = strpos($haystack, $needle);
    if ($pos === false) {
        throw new RuntimeException("hook 0200: anchor for '$what' not found in ObjectSerializer.php");
    }
    return substr($haystack, 0, $pos) . $replace . substr($haystack, $pos + strlen($needle));
}
