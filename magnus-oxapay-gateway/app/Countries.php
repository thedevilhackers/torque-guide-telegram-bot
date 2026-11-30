<?php

declare(strict_types=1);

namespace Gateway;

/**
 * Which country a dialled number goes to, from its international calling code (E.164).
 */
final class Countries
{
    /** Calling code => ISO country code and name. Codes are matched longest first. */
    private const CODES = [
        '1' => ['US', 'USA'],
        '7' => ['RU', 'Russia'], '76' => ['KZ', 'Kazakhstan'], '77' => ['KZ', 'Kazakhstan'],
        '20' => ['EG', 'Egypt'], '27' => ['ZA', 'South Africa'], '30' => ['GR', 'Greece'], '31' => ['NL', 'Netherlands'],
        '32' => ['BE', 'Belgium'], '33' => ['FR', 'France'], '34' => ['ES', 'Spain'], '36' => ['HU', 'Hungary'],
        '39' => ['IT', 'Italy'], '40' => ['RO', 'Romania'], '41' => ['CH', 'Switzerland'], '43' => ['AT', 'Austria'],
        '44' => ['GB', 'United Kingdom'], '45' => ['DK', 'Denmark'], '46' => ['SE', 'Sweden'], '47' => ['NO', 'Norway'],
        '48' => ['PL', 'Poland'], '49' => ['DE', 'Germany'], '51' => ['PE', 'Peru'], '52' => ['MX', 'Mexico'],
        '53' => ['CU', 'Cuba'], '54' => ['AR', 'Argentina'], '55' => ['BR', 'Brazil'], '56' => ['CL', 'Chile'],
        '57' => ['CO', 'Colombia'], '58' => ['VE', 'Venezuela'], '60' => ['MY', 'Malaysia'], '61' => ['AU', 'Australia'],
        '62' => ['ID', 'Indonesia'], '63' => ['PH', 'Philippines'], '64' => ['NZ', 'New Zealand'], '65' => ['SG', 'Singapore'],
        '66' => ['TH', 'Thailand'], '81' => ['JP', 'Japan'], '82' => ['KR', 'South Korea'], '84' => ['VN', 'Vietnam'],
        '86' => ['CN', 'China'], '90' => ['TR', 'Turkey'], '91' => ['IN', 'India'], '92' => ['PK', 'Pakistan'],
        '93' => ['AF', 'Afghanistan'], '94' => ['LK', 'Sri Lanka'], '95' => ['MM', 'Myanmar'], '98' => ['IR', 'Iran'],
        '211' => ['SS', 'South Sudan'], '212' => ['MA', 'Morocco'], '213' => ['DZ', 'Algeria'], '216' => ['TN', 'Tunisia'],
        '218' => ['LY', 'Libya'], '220' => ['GM', 'Gambia'], '221' => ['SN', 'Senegal'], '222' => ['MR', 'Mauritania'],
        '223' => ['ML', 'Mali'], '224' => ['GN', 'Guinea'], '225' => ['CI', "Côte d'Ivoire"], '226' => ['BF', 'Burkina Faso'],
        '227' => ['NE', 'Niger'], '228' => ['TG', 'Togo'], '229' => ['BJ', 'Benin'], '230' => ['MU', 'Mauritius'],
        '231' => ['LR', 'Liberia'], '232' => ['SL', 'Sierra Leone'], '233' => ['GH', 'Ghana'], '234' => ['NG', 'Nigeria'],
        '235' => ['TD', 'Chad'], '236' => ['CF', 'Central African Republic'], '237' => ['CM', 'Cameroon'],
        '238' => ['CV', 'Cape Verde'], '239' => ['ST', 'São Tomé and Príncipe'], '240' => ['GQ', 'Equatorial Guinea'],
        '241' => ['GA', 'Gabon'], '242' => ['CG', 'Congo'], '243' => ['CD', 'DR Congo'], '244' => ['AO', 'Angola'],
        '245' => ['GW', 'Guinea-Bissau'], '246' => ['IO', 'Diego Garcia'], '247' => ['AC', 'Ascension Island'],
        '248' => ['SC', 'Seychelles'], '249' => ['SD', 'Sudan'], '250' => ['RW', 'Rwanda'], '251' => ['ET', 'Ethiopia'],
        '252' => ['SO', 'Somalia'], '253' => ['DJ', 'Djibouti'], '254' => ['KE', 'Kenya'], '255' => ['TZ', 'Tanzania'],
        '256' => ['UG', 'Uganda'], '257' => ['BI', 'Burundi'], '258' => ['MZ', 'Mozambique'], '260' => ['ZM', 'Zambia'],
        '261' => ['MG', 'Madagascar'], '262' => ['RE', 'Réunion / Mayotte'], '263' => ['ZW', 'Zimbabwe'],
        '264' => ['NA', 'Namibia'], '265' => ['MW', 'Malawi'], '266' => ['LS', 'Lesotho'], '267' => ['BW', 'Botswana'],
        '268' => ['SZ', 'Eswatini'], '269' => ['KM', 'Comoros'], '290' => ['SH', 'Saint Helena'], '291' => ['ER', 'Eritrea'],
        '297' => ['AW', 'Aruba'], '298' => ['FO', 'Faroe Islands'], '299' => ['GL', 'Greenland'],
        '350' => ['GI', 'Gibraltar'], '351' => ['PT', 'Portugal'], '352' => ['LU', 'Luxembourg'], '353' => ['IE', 'Ireland'],
        '354' => ['IS', 'Iceland'], '355' => ['AL', 'Albania'], '356' => ['MT', 'Malta'], '357' => ['CY', 'Cyprus'],
        '358' => ['FI', 'Finland'], '359' => ['BG', 'Bulgaria'], '370' => ['LT', 'Lithuania'], '371' => ['LV', 'Latvia'],
        '372' => ['EE', 'Estonia'], '373' => ['MD', 'Moldova'], '374' => ['AM', 'Armenia'], '375' => ['BY', 'Belarus'],
        '376' => ['AD', 'Andorra'], '377' => ['MC', 'Monaco'], '378' => ['SM', 'San Marino'], '380' => ['UA', 'Ukraine'],
        '381' => ['RS', 'Serbia'], '382' => ['ME', 'Montenegro'], '383' => ['XK', 'Kosovo'], '385' => ['HR', 'Croatia'],
        '386' => ['SI', 'Slovenia'], '387' => ['BA', 'Bosnia and Herzegovina'], '389' => ['MK', 'North Macedonia'],
        '420' => ['CZ', 'Czechia'], '421' => ['SK', 'Slovakia'], '423' => ['LI', 'Liechtenstein'],
        '500' => ['FK', 'Falkland Islands'], '501' => ['BZ', 'Belize'], '502' => ['GT', 'Guatemala'], '503' => ['SV', 'El Salvador'],
        '504' => ['HN', 'Honduras'], '505' => ['NI', 'Nicaragua'], '506' => ['CR', 'Costa Rica'], '507' => ['PA', 'Panama'],
        '508' => ['PM', 'Saint Pierre and Miquelon'], '509' => ['HT', 'Haiti'], '590' => ['GP', 'Guadeloupe'],
        '591' => ['BO', 'Bolivia'], '592' => ['GY', 'Guyana'], '593' => ['EC', 'Ecuador'], '594' => ['GF', 'French Guiana'],
        '595' => ['PY', 'Paraguay'], '596' => ['MQ', 'Martinique'], '597' => ['SR', 'Suriname'], '598' => ['UY', 'Uruguay'],
        '599' => ['CW', 'Curaçao'], '670' => ['TL', 'Timor-Leste'], '672' => ['NF', 'Norfolk Island'], '673' => ['BN', 'Brunei'],
        '674' => ['NR', 'Nauru'], '675' => ['PG', 'Papua New Guinea'], '676' => ['TO', 'Tonga'], '677' => ['SB', 'Solomon Islands'],
        '678' => ['VU', 'Vanuatu'], '679' => ['FJ', 'Fiji'], '680' => ['PW', 'Palau'], '681' => ['WF', 'Wallis and Futuna'],
        '682' => ['CK', 'Cook Islands'], '683' => ['NU', 'Niue'], '685' => ['WS', 'Samoa'], '686' => ['KI', 'Kiribati'],
        '687' => ['NC', 'New Caledonia'], '688' => ['TV', 'Tuvalu'], '689' => ['PF', 'French Polynesia'], '690' => ['TK', 'Tokelau'],
        '691' => ['FM', 'Micronesia'], '692' => ['MH', 'Marshall Islands'], '850' => ['KP', 'North Korea'],
        '852' => ['HK', 'Hong Kong'], '853' => ['MO', 'Macau'], '855' => ['KH', 'Cambodia'], '856' => ['LA', 'Laos'],
        '880' => ['BD', 'Bangladesh'], '886' => ['TW', 'Taiwan'], '960' => ['MV', 'Maldives'], '961' => ['LB', 'Lebanon'],
        '962' => ['JO', 'Jordan'], '963' => ['SY', 'Syria'], '964' => ['IQ', 'Iraq'], '965' => ['KW', 'Kuwait'],
        '966' => ['SA', 'Saudi Arabia'], '967' => ['YE', 'Yemen'], '968' => ['OM', 'Oman'], '970' => ['PS', 'Palestine'],
        '971' => ['AE', 'United Arab Emirates'], '972' => ['IL', 'Israel'], '973' => ['BH', 'Bahrain'], '974' => ['QA', 'Qatar'],
        '975' => ['BT', 'Bhutan'], '976' => ['MN', 'Mongolia'], '977' => ['NP', 'Nepal'], '992' => ['TJ', 'Tajikistan'],
        '993' => ['TM', 'Turkmenistan'], '994' => ['AZ', 'Azerbaijan'], '995' => ['GE', 'Georgia'], '996' => ['KG', 'Kyrgyzstan'],
        '998' => ['UZ', 'Uzbekistan'],
        // Not countries: often expensive, and a favourite of fraudsters.
        '800' => ['', 'International freephone'], '808' => ['', 'International shared cost'],
        '870' => ['', 'Inmarsat satellite'], '881' => ['', 'Satellite phone'], '882' => ['', 'International network'],
        '883' => ['', 'International network'], '888' => ['', 'International network'], '979' => ['', 'International premium rate'],
        // +1 numbers outside the USA (area codes).
        '1242' => ['BS', 'Bahamas'], '1246' => ['BB', 'Barbados'], '1264' => ['AI', 'Anguilla'], '1268' => ['AG', 'Antigua and Barbuda'],
        '1284' => ['VG', 'British Virgin Islands'], '1340' => ['VI', 'US Virgin Islands'], '1345' => ['KY', 'Cayman Islands'],
        '1441' => ['BM', 'Bermuda'], '1473' => ['GD', 'Grenada'], '1649' => ['TC', 'Turks and Caicos'], '1658' => ['JM', 'Jamaica'],
        '1664' => ['MS', 'Montserrat'], '1670' => ['MP', 'Northern Mariana Islands'], '1671' => ['GU', 'Guam'],
        '1684' => ['AS', 'American Samoa'], '1721' => ['SX', 'Sint Maarten'], '1758' => ['LC', 'Saint Lucia'],
        '1767' => ['DM', 'Dominica'], '1784' => ['VC', 'Saint Vincent'], '1787' => ['PR', 'Puerto Rico'],
        '1809' => ['DO', 'Dominican Republic'], '1829' => ['DO', 'Dominican Republic'], '1849' => ['DO', 'Dominican Republic'],
        '1868' => ['TT', 'Trinidad and Tobago'], '1869' => ['KN', 'Saint Kitts and Nevis'], '1876' => ['JM', 'Jamaica'],
        '1939' => ['PR', 'Puerto Rico'],
    ];

    /** Canadian area codes (+1). */
    private const CANADA = [204, 226, 236, 249, 250, 263, 289, 306, 343, 354, 365, 367, 368, 382, 403, 416, 418, 428, 431, 437,
        438, 450, 468, 474, 506, 514, 519, 548, 579, 581, 584, 587, 604, 613, 639, 647, 672, 683, 705, 709, 742, 753, 778, 780,
        782, 807, 819, 825, 867, 873, 879, 902, 905, 942];

    /**
     * @return array{code:string,iso:string,name:string,flag:string}|null null when the number has no known calling code
     */
    public static function lookup(string $number): ?array
    {
        $digits = self::international($number);
        if ($digits === '') {
            return null;
        }
        if ($digits[0] === '1' && in_array((int) substr($digits, 1, 3), self::CANADA, true)) {
            return self::entry('1' . substr($digits, 1, 3), ['CA', 'Canada']);
        }
        for ($length = 4; $length >= 1; $length--) {
            $code = substr($digits, 0, $length);
            if (strlen($code) === $length && isset(self::CODES[$code])) {
                return self::entry($code, self::CODES[$code]);
            }
        }

        return null;
    }

    /**
     * The number as international digits: "+44 7700 900123", "0044..." and "011 44..." all become "447700900123".
     * Returns '' for numbers that are not international (they start with 0 after the prefix is removed).
     */
    public static function international(string $number): string
    {
        $digits = (string) preg_replace('/\D+/', '', $number);
        foreach (['00', '011'] as $prefix) {
            if (strpos($digits, $prefix) === 0 && strlen($digits) > strlen($prefix) + 6) {
                $digits = substr($digits, strlen($prefix));
                break;
            }
        }

        return $digits === '' || $digits[0] === '0' ? '' : $digits;
    }

    /** Flag emoji for a two-letter country code ('' for anything else). */
    public static function flag(string $iso): string
    {
        if (!preg_match('/^[A-Z]{2}$/', $iso)) {
            return '';
        }
        $flag = '';
        foreach (str_split($iso) as $letter) {
            $flag .= html_entity_decode('&#' . (0x1F1E6 + ord($letter) - 65) . ';', ENT_NOQUOTES, 'UTF-8');
        }

        return $flag;
    }

    /**
     * @param array{0:string,1:string} $country
     * @return array{code:string,iso:string,name:string,flag:string}
     */
    private static function entry(string $code, array $country): array
    {
        $flag = self::flag($country[0]);
        if ($flag === '') {
            $flag = in_array($code, ['870', '881'], true) ? '🛰' : '🌐';
        }

        return ['code' => $code, 'iso' => $country[0], 'name' => $country[1], 'flag' => $flag];
    }
}
