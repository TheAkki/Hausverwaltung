<?php

namespace Tests\Unit;

use App\Rules\ValidIban;
use Tests\TestCase;

class ValidIbanTest extends TestCase
{
    private function failureFor(string $iban): ?string
    {
        $failed = null;
        (new ValidIban)->validate('iban', $iban, function ($message) use (&$failed) {
            $failed = $message;
        });

        return $failed;
    }

    public function test_valid_ibans_pass(): void
    {
        $this->assertNull($this->failureFor('DE89370400440532013000'));
        $this->assertNull($this->failureFor('GB29NWBK60161331926819'));
        $this->assertNull($this->failureFor('FR1420041010050500013M02606'));
    }

    public function test_valid_iban_with_spaces_passes(): void
    {
        $this->assertNull($this->failureFor('DE89 3704 0044 0532 0130 00'));
    }

    public function test_wrong_checksum_fails(): void
    {
        $this->assertNotNull($this->failureFor('DE89370400440532013001'));
    }

    public function test_malformed_value_fails(): void
    {
        $this->assertNotNull($this->failureFor('not an iban'));
        $this->assertNotNull($this->failureFor('DE123'));
    }

    // KI-generiert: Länge zählt ohne Leerzeichen, gemeinsame Prüffunktion problem().
    public function test_a_long_iban_written_in_blocks_passes_although_it_exceeds_34_characters_with_spaces(): void
    {
        $spaced = 'LC55 HEMM 0001 0001 0012 0012 0002 3015';

        $this->assertGreaterThan(ValidIban::MAX_LENGTH, strlen($spaced));
        $this->assertNull($this->failureFor($spaced));
    }

    // KI-generiert
    public function test_more_than_34_characters_without_spaces_fail_with_a_length_message(): void
    {
        $this->assertSame(
            'Die IBAN darf ohne Leerzeichen höchstens 34 Zeichen haben.',
            $this->failureFor('DE89'.str_repeat('1', ValidIban::MAX_LENGTH - 3)),
        );
    }

    // KI-generiert
    public function test_an_input_longer_than_the_database_column_fails(): void
    {
        $this->assertSame(
            'Die Eingabe für die IBAN ist zu lang.',
            $this->failureFor('DE89370400440532013000'.str_repeat(' ', ValidIban::MAX_INPUT_LENGTH)),
        );
    }

    // KI-generiert
    public function test_problem_returns_null_for_a_valid_iban_and_the_message_otherwise(): void
    {
        $this->assertNull(ValidIban::problem('de89 3704 0044 0532 0130 00'));
        $this->assertSame('Die IBAN-Prüfsumme ist ungültig.', ValidIban::problem('DE89370400440532013001'));
        $this->assertSame('Die IBAN hat kein gültiges Format.', ValidIban::problem('DE123'));
        $this->assertSame('Die IBAN hat kein gültiges Format.', ValidIban::problem(''));
    }
}
