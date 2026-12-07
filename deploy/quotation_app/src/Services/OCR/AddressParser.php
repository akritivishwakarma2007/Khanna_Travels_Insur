<?php
/**
 * quotation_app/src/Services/OCR/AddressParser.php
 * Indian Address Parser, State Normalizer, and PIN Code Lookup Service.
 * Exact parity with server/services/ocr/addressParser.js.
 */

declare(strict_types=1);

namespace Services\OCR;

class AddressParser {
    public const INDIAN_STATES = [
        'Andhra Pradesh', 'Arunachal Pradesh', 'Assam', 'Bihar', 'Chhattisgarh',
        'Goa', 'Gujarat', 'Haryana', 'Himachal Pradesh', 'Jharkhand', 'Karnataka',
        'Kerala', 'Madhya Pradesh', 'Maharashtra', 'Manipur', 'Meghalaya', 'Mizoram',
        'Nagaland', 'Odisha', 'Punjab', 'Rajasthan', 'Sikkim', 'Tamil Nadu',
        'Telangana', 'Tripura', 'Uttar Pradesh', 'Uttarakhand', 'West Bengal',
        'Andaman and Nicobar Islands', 'Chandigarh',
        'Dadra and Nagar Haveli and Daman and Diu', 'Delhi', 'Jammu and Kashmir',
        'Ladakh', 'Lakshadweep', 'Puducherry'
    ];

    public const STATE_ALIASES = [
        'AP' => 'Andhra Pradesh', 'ANDHRA PRADESH' => 'Andhra Pradesh',
        'AR' => 'Arunachal Pradesh', 'ARUNACHAL PRADESH' => 'Arunachal Pradesh',
        'AS' => 'Assam', 'ASSAM' => 'Assam',
        'BR' => 'Bihar', 'BIHAR' => 'Bihar',
        'CG' => 'Chhattisgarh', 'CHHATTISGARH' => 'Chhattisgarh', 'CHATTISGARH' => 'Chhattisgarh',
        'GA' => 'Goa', 'GOA' => 'Goa',
        'GJ' => 'Gujarat', 'GUJ' => 'Gujarat', 'GUJARAT' => 'Gujarat',
        'HR' => 'Haryana', 'HARYANA' => 'Haryana',
        'HP' => 'Himachal Pradesh', 'HIMACHAL PRADESH' => 'Himachal Pradesh',
        'JH' => 'Jharkhand', 'JHARKHAND' => 'Jharkhand',
        'KA' => 'Karnataka', 'KARNATAKA' => 'Karnataka',
        'KL' => 'Kerala', 'KERALA' => 'Kerala',
        'MP' => 'Madhya Pradesh', 'MADHYA PRADESH' => 'Madhya Pradesh',
        'MH' => 'Maharashtra', 'MAHARASHTRA' => 'Maharashtra',
        'MN' => 'Manipur', 'MANIPUR' => 'Manipur',
        'ML' => 'Meghalaya', 'MEGHALAYA' => 'Meghalaya',
        'MZ' => 'Mizoram', 'MIZORAM' => 'Mizoram',
        'NL' => 'Nagaland', 'NAGALAND' => 'Nagaland',
        'OR' => 'Odisha', 'ODISHA' => 'Odisha', 'ORISSA' => 'Odisha',
        'PB' => 'Punjab', 'PUNJAB' => 'Punjab',
        'RJ' => 'Rajasthan', 'RAJ' => 'Rajasthan', 'RAJASTHAN' => 'Rajasthan',
        'SK' => 'Sikkim', 'SIKKIM' => 'Sikkim',
        'TN' => 'Tamil Nadu', 'TAMIL NADU' => 'Tamil Nadu', 'TAMILNADU' => 'Tamil Nadu',
        'TS' => 'Telangana', 'TG' => 'Telangana', 'TELANGANA' => 'Telangana',
        'TR' => 'Tripura', 'TRIPURA' => 'Tripura',
        'UP' => 'Uttar Pradesh', 'UTTAR PRADESH' => 'Uttar Pradesh',
        'UK' => 'Uttarakhand', 'UA' => 'Uttarakhand', 'UTTARAKHAND' => 'Uttarakhand', 'UTTARANCHAL' => 'Uttarakhand',
        'WB' => 'West Bengal', 'WEST BENGAL' => 'West Bengal', 'BENGAL' => 'West Bengal',
        'AN' => 'Andaman and Nicobar Islands', 'ANDAMAN AND NICOBAR' => 'Andaman and Nicobar Islands',
        'CHANDIGARH' => 'Chandigarh', 'CH' => 'Chandigarh',
        'DNHDD' => 'Dadra and Nagar Haveli and Daman and Diu', 'DAMAN AND DIU' => 'Dadra and Nagar Haveli and Daman and Diu',
        'DL' => 'Delhi', 'DELHI' => 'Delhi', 'NEW DELHI' => 'Delhi', 'NCT OF DELHI' => 'Delhi',
        'JK' => 'Jammu and Kashmir', 'J&K' => 'Jammu and Kashmir', 'JAMMU & KASHMIR' => 'Jammu and Kashmir', 'JAMMU AND KASHMIR' => 'Jammu and Kashmir',
        'LA' => 'Ladakh', 'LADAKH' => 'Ladakh',
        'LD' => 'Lakshadweep', 'LAKSHADWEEP' => 'Lakshadweep',
        'PY' => 'Puducherry', 'PUDUCHERRY' => 'Puducherry', 'PONDICHERRY' => 'Puducherry',
    ];

    public const LOCAL_PIN_MAP = [
        '110016' => ['city' => 'New Delhi', 'district' => 'South Delhi', 'state' => 'Delhi'],
        '110001' => ['city' => 'New Delhi', 'district' => 'Central Delhi', 'state' => 'Delhi'],
        '600020' => ['city' => 'Chennai', 'district' => 'Chennai', 'state' => 'Tamil Nadu'],
        '302006' => ['city' => 'Jaipur', 'district' => 'Jaipur', 'state' => 'Rajasthan'],
        '400050' => ['city' => 'Mumbai', 'district' => 'Mumbai Suburban', 'state' => 'Maharashtra'],
        '400001' => ['city' => 'Mumbai', 'district' => 'Mumbai', 'state' => 'Maharashtra'],
        '560001' => ['city' => 'Bengaluru', 'district' => 'Bengaluru Urban', 'state' => 'Karnataka'],
        '500001' => ['city' => 'Hyderabad', 'district' => 'Hyderabad', 'state' => 'Telangana'],
        '700001' => ['city' => 'Kolkata', 'district' => 'Kolkata', 'state' => 'West Bengal'],
        '380001' => ['city' => 'Ahmedabad', 'district' => 'Ahmedabad', 'state' => 'Gujarat'],
        '411001' => ['city' => 'Pune', 'district' => 'Pune', 'state' => 'Maharashtra'],
    ];

    public const PIN_PREFIX_STATE_MAP = [
        '11' => ['state' => 'Delhi', 'city' => 'Delhi'],
        '12' => ['state' => 'Haryana', 'city' => 'Gurgaon'],
        '13' => ['state' => 'Haryana', 'city' => 'Ambala'],
        '14' => ['state' => 'Punjab', 'city' => 'Ludhiana'],
        '15' => ['state' => 'Punjab', 'city' => 'Bathinda'],
        '16' => ['state' => 'Chandigarh', 'city' => 'Chandigarh'],
        '17' => ['state' => 'Himachal Pradesh', 'city' => 'Shimla'],
        '18' => ['state' => 'Jammu and Kashmir', 'city' => 'Jammu'],
        '19' => ['state' => 'Jammu and Kashmir', 'city' => 'Srinagar'],
        '20' => ['state' => 'Uttar Pradesh', 'city' => 'Noida'],
        '21' => ['state' => 'Uttar Pradesh', 'city' => 'Allahabad'],
        '22' => ['state' => 'Uttar Pradesh', 'city' => 'Lucknow'],
        '23' => ['state' => 'Uttar Pradesh', 'city' => 'Varanasi'],
        '24' => ['state' => 'Uttarakhand', 'city' => 'Dehradun'],
        '25' => ['state' => 'Uttar Pradesh', 'city' => 'Meerut'],
        '26' => ['state' => 'Uttarakhand', 'city' => 'Nainital'],
        '27' => ['state' => 'Uttar Pradesh', 'city' => 'Gorakhpur'],
        '28' => ['state' => 'Uttar Pradesh', 'city' => 'Agra'],
        '30' => ['state' => 'Rajasthan', 'city' => 'Jaipur'],
        '31' => ['state' => 'Rajasthan', 'city' => 'Udaipur'],
        '32' => ['state' => 'Rajasthan', 'city' => 'Kota'],
        '33' => ['state' => 'Rajasthan', 'city' => 'Bikaner'],
        '34' => ['state' => 'Rajasthan', 'city' => 'Jodhpur'],
        '36' => ['state' => 'Gujarat', 'city' => 'Rajkot'],
        '37' => ['state' => 'Gujarat', 'city' => 'Jamnagar'],
        '38' => ['state' => 'Gujarat', 'city' => 'Ahmedabad'],
        '39' => ['state' => 'Gujarat', 'city' => 'Surat'],
        '40' => ['state' => 'Maharashtra', 'city' => 'Mumbai'],
        '41' => ['state' => 'Maharashtra', 'city' => 'Pune'],
        '42' => ['state' => 'Maharashtra', 'city' => 'Nashik'],
        '43' => ['state' => 'Maharashtra', 'city' => 'Aurangabad'],
        '44' => ['state' => 'Maharashtra', 'city' => 'Nagpur'],
        '45' => ['state' => 'Madhya Pradesh', 'city' => 'Indore'],
        '46' => ['state' => 'Madhya Pradesh', 'city' => 'Bhopal'],
        '47' => ['state' => 'Madhya Pradesh', 'city' => 'Gwalior'],
        '48' => ['state' => 'Madhya Pradesh', 'city' => 'Jabalpur'],
        '49' => ['state' => 'Chhattisgarh', 'city' => 'Raipur'],
        '50' => ['state' => 'Telangana', 'city' => 'Hyderabad'],
        '51' => ['state' => 'Andhra Pradesh', 'city' => 'Tirupati'],
        '52' => ['state' => 'Andhra Pradesh', 'city' => 'Vijayawada'],
        '53' => ['state' => 'Andhra Pradesh', 'city' => 'Visakhapatnam'],
        '56' => ['state' => 'Karnataka', 'city' => 'Bengaluru'],
        '57' => ['state' => 'Karnataka', 'city' => 'Mangalore'],
        '58' => ['state' => 'Karnataka', 'city' => 'Hubli'],
        '59' => ['state' => 'Karnataka', 'city' => 'Belgaum'],
        '60' => ['state' => 'Tamil Nadu', 'city' => 'Chennai'],
        '61' => ['state' => 'Tamil Nadu', 'city' => 'Thanjavur'],
        '62' => ['state' => 'Tamil Nadu', 'city' => 'Madurai'],
        '63' => ['state' => 'Tamil Nadu', 'city' => 'Salem'],
        '64' => ['state' => 'Tamil Nadu', 'city' => 'Coimbatore'],
        '67' => ['state' => 'Kerala', 'city' => 'Kozhikode'],
        '68' => ['state' => 'Kerala', 'city' => 'Kochi'],
        '69' => ['state' => 'Kerala', 'city' => 'Thiruvananthapuram'],
        '70' => ['state' => 'West Bengal', 'city' => 'Kolkata'],
        '71' => ['state' => 'West Bengal', 'city' => 'Howrah'],
        '72' => ['state' => 'West Bengal', 'city' => 'Midnapore'],
        '73' => ['state' => 'West Bengal', 'city' => 'Siliguri'],
        '74' => ['state' => 'West Bengal', 'city' => 'North 24 Parganas'],
        '75' => ['state' => 'Odisha', 'city' => 'Bhubaneswar'],
        '76' => ['state' => 'Odisha', 'city' => 'Cuttack'],
        '77' => ['state' => 'Odisha', 'city' => 'Sambalpur'],
        '78' => ['state' => 'Assam', 'city' => 'Guwahati'],
        '79' => ['state' => 'Tripura', 'city' => 'Agartala'],
        '80' => ['state' => 'Bihar', 'city' => 'Patna'],
        '81' => ['state' => 'Bihar', 'city' => 'Bhagalpur'],
        '82' => ['state' => 'Bihar', 'city' => 'Gaya'],
        '83' => ['state' => 'Jharkhand', 'city' => 'Ranchi'],
        '84' => ['state' => 'Bihar', 'city' => 'Muzaffarpur'],
        '85' => ['state' => 'Bihar', 'city' => 'Purnia'],
    ];

    public static function fixPinOcrChars(?string $token): string {
        if (!$token) {
            return '';
        }
        return str_replace(
            ['O', 'o', 'I', 'l', '|', 'i', 'S', 's', 'B', 'b'],
            ['0', '0', '1', '1', '1', '1', '5', '5', '8', '8'],
            $token
        );
    }

    public static function cleanCity(?string $city): ?string {
        if (!$city || !is_string($city)) {
            return null;
        }
        $c = trim(preg_replace('/\s+/', ' ', $city));
        if (preg_match('/^(null|undefined|none|n\/a|nil)$/i', $c)) {
            return null;
        }
        return ucwords(strtolower($c)) ?: null;
    }

    public static function cleanState(?string $state): ?string {
        if (!$state || !is_string($state)) {
            return null;
        }
        $s = strtoupper(trim(preg_replace('/\s+/', ' ', $state)));
        if (isset(self::STATE_ALIASES[$s])) {
            return self::STATE_ALIASES[$s];
        }
        return ucwords(strtolower($s)) ?: null;
    }

    public static function cleanCountry(?string $country): ?string {
        if (!$country || !is_string($country)) {
            return 'India';
        }
        $c = trim($country);
        if (preg_match('/^(null|undefined|none|n\/a|nil)$/i', $c)) {
            return 'India';
        }
        if (preg_match('/^(ind|india|indian)$/i', $c)) {
            return 'India';
        }
        return ucwords(strtolower($c)) ?: 'India';
    }

    public static function parseIndianAddressSync(?string $address, array $options = []): array {
        if (!$address || !is_string($address)) {
            return [
                'addressLine'   => null,
                'city'          => null,
                'state'         => null,
                'pinCode'       => null,
                'country'       => 'India',
                'lowConfidence' => [],
                'fieldStatuses' => [],
            ];
        }

        $raw = trim($address);
        $clean = preg_replace('/[\r\n]+/', ', ', $raw);
        $clean = preg_replace('/\s+/', ' ', $clean);

        $lowConfidence = [];
        $fieldStatuses = [];

        // 1. Extract PIN Code (6 digits, first digit 1-9)
        $pinCode = null;
        if (preg_match('/\b([1-9][0-9]{5})\b/', $clean, $mPin)) {
            $pinCode = $mPin[1];
        } else {
            // Try OCR repair on potential PIN tokens
            $tokens = preg_split('/[\s,\.\-]+/', $clean);
            foreach ($tokens as $t) {
                if (strlen($t) === 6) {
                    $fixed = self::fixPinOcrChars($t);
                    if (preg_match('/^[1-9][0-9]{5}$/', $fixed)) {
                        $pinCode = $fixed;
                        $lowConfidence[] = 'pinCode';
                        $fieldStatuses['pinCode'] = ['status' => 'orange', 'message' => 'Corrected OCR misread in PIN code'];
                        break;
                    }
                }
            }
        }

        // 2. Identify State
        $matchedState = null;
        $stateKeyFound = null;

        foreach (self::STATE_ALIASES as $alias => $canonical) {
            $pattern = '/\b' . preg_quote($alias, '/') . '\b/i';
            if (preg_match($pattern, $clean, $mState, PREG_OFFSET_CAPTURE)) {
                $matchedState = $canonical;
                $stateKeyFound = $mState[0][0];
                break;
            }
        }

        // 3. Fallback PIN prefix lookup if state/city missing
        $pinInfo = null;
        if ($pinCode) {
            if (isset(self::LOCAL_PIN_MAP[$pinCode])) {
                $pinInfo = self::LOCAL_PIN_MAP[$pinCode];
            } else {
                $prefix = substr($pinCode, 0, 2);
                if (isset(self::PIN_PREFIX_STATE_MAP[$prefix])) {
                    $pinInfo = self::PIN_PREFIX_STATE_MAP[$prefix];
                }
            }
        }

        if (!$matchedState && $pinInfo && !empty($pinInfo['state'])) {
            $matchedState = $pinInfo['state'];
            $lowConfidence[] = 'state';
            $fieldStatuses['state'] = ['status' => 'orange', 'message' => 'Deduced state from PIN code'];
        }

        // 4. Identify City
        $city = null;
        if ($pinInfo && !empty($pinInfo['city'])) {
            $city = $pinInfo['city'];
        }

        // Try extracting city preceding state or PIN code
        if (!$city) {
            $segments = array_map('trim', explode(',', $clean));
            $segCount = count($segments);
            for ($i = 0; $i < $segCount; $i++) {
                if ($stateKeyFound && stripos($segments[$i], $stateKeyFound) !== false && $i > 0) {
                    $candidate = trim(preg_replace('/[^A-Za-z\s]/', '', $segments[$i - 1]));
                    if ($candidate && strlen($candidate) >= 3 && strlen($candidate) <= 30) {
                        $city = ucwords(strtolower($candidate));
                        break;
                    }
                }
            }
        }

        if (!$city && $matchedState === 'Delhi') {
            $city = 'Delhi';
        }

        // 5. Build addressLine (remainder without state, PIN, country)
        $addrLine = $clean;
        if ($pinCode) {
            $addrLine = preg_replace('/\b' . preg_quote($pinCode, '/') . '\b/', '', $addrLine);
        }
        if ($stateKeyFound) {
            $addrLine = preg_replace('/\b' . preg_quote($stateKeyFound, '/') . '\b/i', '', $addrLine);
        }
        $addrLine = preg_replace('/\b(India|INDIA|Pin|PIN|Pincode|PINCODE|Postal)\b/i', '', $addrLine);
        $addrLine = preg_replace('/[,\s]+$/', '', $addrLine);
        $addrLine = preg_replace('/^[,\s]+/', '', $addrLine);
        $addrLine = preg_replace('/,\s*,/', ',', $addrLine);
        $addrLine = trim(preg_replace('/\s+/', ' ', $addrLine));

        return [
            'addressLine'   => $addrLine ?: $raw,
            'city'          => self::cleanCity($city),
            'state'         => self::cleanState($matchedState),
            'pinCode'       => $pinCode,
            'country'       => 'India',
            'lowConfidence' => array_values(array_unique($lowConfidence)),
            'fieldStatuses' => $fieldStatuses,
        ];
    }

    public static function lookupPinCode(string $pin): ?array {
        $cleanPin = preg_replace('/\D/', '', $pin);
        if (strlen($cleanPin) !== 6) {
            return null;
        }

        if (isset(self::LOCAL_PIN_MAP[$cleanPin])) {
            return self::LOCAL_PIN_MAP[$cleanPin];
        }

        $prefix = substr($cleanPin, 0, 2);
        if (isset(self::PIN_PREFIX_STATE_MAP[$prefix])) {
            return self::PIN_PREFIX_STATE_MAP[$prefix];
        }

        // Optional India Post API lookup with 2-second timeout
        if (function_exists('curl_init')) {
            $ch = curl_init("https://api.postalpincode.in/pincode/{$cleanPin}");
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
            curl_setopt($ch, CURLOPT_TIMEOUT, 2);
            $res = curl_exec($ch);
            $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);

            if ($code === 200 && is_string($res)) {
                $json = json_decode($res, true);
                if (!empty($json[0]['PostOffice'][0])) {
                    $po = $json[0]['PostOffice'][0];
                    return [
                        'city'     => $po['District'] ?? $po['Name'] ?? 'City',
                        'district' => $po['District'] ?? '',
                        'state'    => $po['State'] ?? '',
                    ];
                }
            }
        }

        return null;
    }
}
