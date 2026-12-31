<?php

declare(strict_types=1);

include_once __DIR__ . '/stubs/Validator.php';

/**
 * Prüft library.json sowie module.json, form.json und locale.json des Moduls.
 */
class LibraryTest extends TestCaseSymconValidation
{
    public function testValidateLibrary(): void
    {
        $this->validateLibrary(__DIR__ . '/..');
    }

    public function testValidateSwitch(): void
    {
        $this->validateModule(__DIR__ . '/../Network Switch');
    }
}
