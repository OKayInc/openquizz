<?php

namespace App\Domain\Questions;

/** Shared authoring choices for catalogue versions and event questions. */
final class QuestionClassificationOptions
{
    private static ?array $countryOptions = null;

    public static function educationLevels(): array
    {
        $levels = ['No formal education', 'Preschool', 'Kindergarten'];
        foreach (range(1, 12) as $grade) {
            $levels[] = 'Grade '.$grade;
        }
        $levels = [...$levels, 'Trade / vocational school', 'College / CEGEP', 'Undergraduate degree', "Master's degree", 'Doctorate'];

        return array_combine($levels, $levels);
    }

    public static function countries(): array
    {
        if (self::$countryOptions === null) {
            $data = json_decode(file_get_contents(__DIR__.'/../../../resources/data/countries.json'), true, 512, JSON_THROW_ON_ERROR);
            self::$countryOptions = $data['countries'];
        }

        return self::$countryOptions;
    }

    public static function audienceSuggestions(): array
    {
        return [
            'Families', 'Children', 'Teenagers', 'Adults', 'Seniors',
            'Primary students', 'Secondary students', 'College students', 'University students',
        ];
    }
}
