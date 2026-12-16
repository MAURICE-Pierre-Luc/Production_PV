<?php
// tests/Service/file_get_contents_stub.php

namespace App\Service;

/**
 * Stub de file_get_contents() qui lit la réponse depuis une variable globale.
 *
 * Dans chaque test, vous devez initialiser :
 *   $GLOBALS['victronCsvProcessorTestStubResponses'] = [
 *       '<URL>' => '<JSON‑string or false>',
 *   ];
 */
function file_get_contents(string $url)
{
    return $GLOBALS['victronCsvProcessorTestStubResponses'][$url] ?? false;
}
