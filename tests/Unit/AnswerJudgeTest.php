<?php

namespace Tests\Unit;

use App\Domain\Gameplay\AnswerJudge;
use PHPUnit\Framework\TestCase;

class AnswerJudgeTest extends TestCase
{
    public function test_exact_text_folds_case_accents_spacing_and_punctuation_but_never_guesses(): void
    {
        $key = ['exact_answer' => 'Montréal, Québec', 'alternative_answers' => ['Spider-Man', "O'Connor", '0']];
        foreach ([" MONTREAL   Que\u{301}bec ", "montréal\tquébec", 'Spiderman', 'O’CONNOR', '0'] as $answer) {
            $this->assertTrue(AnswerJudge::matches('text', $answer, $key));
        }
        foreach (['MontrealQuebec', 'Montreal', 'Monteral Quebec', 'O Connor', '---', ''] as $answer) {
            $this->assertFalse(AnswerJudge::matches('text', $answer, $key));
        }
        $this->assertTrue(AnswerJudge::matches('text', '東京', ['exact_answer' => '東京']));
        $this->assertFalse(AnswerJudge::matches('text', '京都', ['exact_answer' => '東京']));
    }

    public function test_numbers_are_exact_even_beyond_float_precision(): void
    {
        $this->assertTrue(AnswerJudge::matches('number', '-003,140', ['exact_answer' => '−3.14']));
        $this->assertTrue(AnswerJudge::matches('number', '-0', ['exact_answer' => '0,00']));
        $this->assertTrue(AnswerJudge::matches('number', '+3,1400', ['exact_answer' => '3.14']));
        $this->assertFalse(AnswerJudge::matches('number', '3.14', ['exact_answer' => '-3.14']));
        $this->assertFalse(AnswerJudge::matches('number', '3.14', ['exact_answer' => '3.140000000000000000000001']));
        $this->assertFalse(AnswerJudge::matches('number', '9007199254740993', ['exact_answer' => '9007199254740992']));
        foreach (['1e4', '1,000.3', '3,14,6', '2.4kg', '--4', '', '3 40', '1/2', 'NaN'] as $invalid) {
            $this->assertFalse(AnswerJudge::valid('number', $invalid, []));
        }
    }

    public function test_dates_and_option_ids_are_strict(): void
    {
        $this->assertTrue(AnswerJudge::matches('date', '2028-02-29', ['exact_answer' => '2028-02-29']));
        $this->assertFalse(AnswerJudge::matches('date', '2028-02-28', ['exact_answer' => '2028-02-29']));
        foreach (['2027-02-29', '0000-01-01', '2027-01', '2027-1-1', 'December'] as $invalid) {
            $this->assertFalse(AnswerJudge::valid('date', $invalid, []));
        }
        $this->assertFalse(AnswerJudge::valid('multiple_choice', 'b', ['options' => [['id' => 'a', 'label' => 'b']]]));
        $this->assertTrue(AnswerJudge::valid('multiple_choice', 'a', ['options' => [['id' => 'a']]]));
        $this->assertFalse(AnswerJudge::matches('multiple_choice', 'b', ['correct_option_ids' => ['a']]));
    }
}
