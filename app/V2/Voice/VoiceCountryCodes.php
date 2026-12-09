<?php

namespace App\V2\Voice;

/**
 * International calling codes. Used to recognise a number written without its "+", such as
 * 447911123456 from a spreadsheet, where the "+" was lost when the file was saved.
 */
class VoiceCountryCodes
{
    private const CODES = [
        '1', '7', '20', '27', '30', '31', '32', '33', '34', '36', '39', '40', '41', '43', '44', '45', '46', '47', '48', '49',
        '51', '52', '53', '54', '55', '56', '57', '58', '60', '61', '62', '63', '64', '65', '66', '81', '82', '84', '86',
        '90', '91', '92', '93', '94', '95', '98', '211', '212', '213', '216', '218', '220', '221', '222', '223', '224',
        '225', '226', '227', '228', '229', '230', '231', '232', '233', '234', '235', '236', '237', '238', '239', '240',
        '241', '242', '243', '244', '245', '246', '247', '248', '249', '250', '251', '252', '253', '254', '255', '256',
        '257', '258', '260', '261', '262', '263', '264', '265', '266', '267', '268', '269', '290', '291', '297', '298',
        '299', '350', '351', '352', '353', '354', '355', '356', '357', '358', '359', '370', '371', '372', '373', '374',
        '375', '376', '377', '378', '380', '381', '382', '383', '385', '386', '387', '389', '420', '421', '423', '500',
        '501', '502', '503', '504', '505', '506', '507', '508', '509', '590', '591', '592', '593', '594', '595', '596',
        '597', '598', '599', '670', '672', '673', '674', '675', '676', '677', '678', '679', '680', '681', '682', '683',
        '685', '686', '687', '688', '689', '690', '691', '692', '850', '852', '853', '855', '856', '880', '886', '960',
        '961', '962', '963', '964', '965', '966', '967', '968', '970', '971', '972', '973', '974', '975', '976', '977',
        '978', '979', '980', '981', '982', '992', '993', '994', '995', '996', '998',
    ];

    /** The calling code at the start of an international number such as +2348012345678, or null. */
    public static function callingCodeOf(string $e164): ?string
    {
        $digits = ltrim($e164, '+');
        static $lookup = null;
        $lookup ??= array_flip(self::CODES);

        for ($length = 3; $length >= 1; $length--) {
            if (isset($lookup[substr($digits, 0, $length)])) {
                return substr($digits, 0, $length);
            }
        }

        return null;
    }

    /** A number of digits with no "+": it has a country code, and is long enough to be international. */
    public static function withCountryCode(string $digits): ?string
    {
        // A national number is 10 digits or fewer, so an 11+ digit number is taken as international.
        // This keeps UK (07…), US and Canada local numbers from being mistaken for a code.
        if (strlen($digits) < 11 || strlen($digits) > 15 || $digits[0] === '0') {
            return null;
        }

        static $lookup = null;
        $lookup ??= array_flip(self::CODES);

        for ($length = 3; $length >= 1; $length--) {
            if (isset($lookup[substr($digits, 0, $length)])) {
                return '+'.$digits;
            }
        }

        return null;
    }
}
