<?php

/*
 * Validates a story JSON file against resources/schema/story-v1.schema.json.
 * Usage: php docker/validate-json.php story.json
 */

use Opis\JsonSchema\Errors\ErrorFormatter;
use Opis\JsonSchema\Validator;

require __DIR__.'/../vendor/autoload.php';

$file = $argv[1] ?? '';
$data = json_decode((string) @file_get_contents($file));

if ($data === null) {
    fwrite(STDERR, "Not JSON: {$file}\n");
    exit(2);
}

$schema = json_decode((string) file_get_contents(__DIR__.'/../resources/schema/story-v1.schema.json'));
$result = (new Validator)->validate($data, $schema);

if (! $result->isValid()) {
    fwrite(STDERR, json_encode((new ErrorFormatter)->format($result->error()), JSON_PRETTY_PRINT)."\n");
    exit(1);
}

printf("%s is valid: %s story with %d slides (%s).\n", $file, $data->public ? 'public' : 'private', count($data->slides), implode(', ', array_map(static fn ($slide) => $slide->id, $data->slides)));
