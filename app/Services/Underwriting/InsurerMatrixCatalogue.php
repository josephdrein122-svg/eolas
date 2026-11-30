<?php

namespace App\Services\Underwriting;

/**
 * Reviewed extract of "Insurer Matrix - Private Car Updated.xlsx".
 * Original wording is kept. A statement becomes a rule only where its meaning is clear.
 * Nothing in this catalogue is approved or active until a manager confirms it.
 */
class InsurerMatrixCatalogue
{
    public function workbook(): string
    {
        return 'Insurer Matrix - Private Car Updated.xlsx';
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function schemes(): array
    {
        return [
            $this->scheme('allianz', 'Allianz', 'B', 'MAKE LIVE', 'Allianz', null, false, true, [
                'contacts' => [
                    ['Contact numbers', 'Broker support i.e LV clear override 03306785556'],
                    ['Contact emails', 'personalbrokerbespoke@allianz.co.uk michael.flowers@lv.co.uk ryan.judd@lv.co.uk julie.carter@lv.co.uk - If out of office their ops team is personalbrokermotor@allianz.co.uk'],
                    ['Claims numbers', 'AD-0330 678 5950 WS-03306785590'],
                ],
                'appetite' => [
                    ['Age', '19'],
                    ['Occupations excluded', 'footballer in premiership and championship, horse racing, Boxing, Media'],
                    ['Drivers', 'Insurered and 4 named drivers.Any driver'],
                    ['Licence type', 'Wont accept International or Provisional License'],
                    ['Convictions', 'Bespoke'],
                    ['Claims', 'Wont accept 2 fault claims in 3 years'],
                    ['Exclusions / extra information', 'International License. Minimum car value £2,000 will not lok at ages 76 at new biz'],
                    ['Thrifty cars', 'REFER'],
                ],
                'terms' => [
                    ['Cancellation', 'pro-rata'],
                    ['Windscreen excess', '75'],
                    ['Driving other cars', 'DOC available to PH aged 25 and over provided not employed within the armed forces, motor trade, student, or unemployed. PH MUST have UK licence.'],
                    ['EU cover', '90 days'],
                ],
                'documents' => [
                    ['New business documents', 'DL - ALL drivers / Summaries - ALL drivers / NCB if advised / Tracker cert - If END applies'],
                    ['Renewal documents', 'DL / My licence / Tracker cert if required'],
                ],
                'notes' => [
                    ['Benefits', 'UK Based insurer, top customer service and excellent claims handling service'],
                    ['Intro', 'Fleet experience or sponsored cars - PC Schemes can mirror NCB and offer discounts'],
                    ['Processing', 'EDI (Can be manual)'],
                ],
            ], [
                'Commission is stored as written (0.11). The workbook does not say whether this is a percentage or a factor.',
                'The contact-number cell mixes a broker-support number with an override description, so agents do not see that cell.',
                'Occupation exclusions name leagues and activities the quotation cannot identify on their own, so they stay as guidance.',
                'Two fault claims in three years stays as guidance because fault-claim counts are not stored as separate answers.',
                'Thrifty is a referral note, not an automatic exclusion.',
            ], [
                $this->rule('min-age', 'age', 'minimum', '19', 'outside_appetite', 'The matrix states a minimum age of 19.', 'Age: 19'),
                $this->rule('max-age', 'age', 'maximum', '75', 'outside_appetite', 'The matrix says new business is not looked at from age 76.', 'Exclusions / extra information: will not lok at ages 76 at new biz'),
                $this->rule('provisional', 'licence', 'not_accepted', 'provisional', 'outside_appetite', 'Provisional licences are not accepted under the configured criteria.', 'Licence type: Wont accept International or Provisional License'),
                $this->rule('international', 'licence', 'not_accepted', 'international', 'outside_appetite', 'International driving licences are not accepted under the configured criteria.', 'Licence type: Wont accept International or Provisional License'),
                $this->rule('min-value', 'vehicle_value', 'minimum', '2000', 'outside_appetite', 'The matrix states a minimum car value of £2,000.', 'Exclusions / extra information: Minimum car value £2,000'),
            ], 'YES - REF IS FLAT', '0.11', 'EDI (Can be manual)', 'UK Based insurer, top customer service and excellent claims handling service'),

            $this->scheme('meteorwrite', 'Meteorwrite', 'C', 'TRANSFER', 'Meteorwrite', null, false, false, [
                'contacts' => [
                    ['Contact numbers', 'Phone: 01702 939760 (24 hours a day, 365 days a year). Email: MWClaims@meteorwrite.co.uk. Windscreen claims: 0333 555 5909'],
                    ['Contact emails', 'quotes@meteorwrite.co.uk cover@meteorwrite.co.uk , jamie@meteorwrite.co.uk underwritting@mtorwrite.co.uk'],
                    ['Claims numbers', 'New:01702939770 Existing:03335555909 newclaims@meteorwrite.co.uk for windscreens with hisscox refer to schedule page 7 appointment setter.'],
                ],
                'appetite' => [
                    ['Age', '21+'],
                    ['Occupations excluded', 'High profile, jockeys, non full time sports'],
                    ['Licence type', 'Will look at all apart from provisional. Licence must be held for 12 months+'],
                    ['Convictions', 'Bespoke'],
                    ['Exclusions / extra information', 'EXCL: Jockeys, part time sports, prem league. WILL look at Champo, Scottish Prem (not Celtic or Rangers) and WSL'],
                    ['Fees', '£30 fee'],
                ],
                'terms' => [
                    ['Cancellation', 'pro-rata'],
                    ['Excess', 'As per quote doc'],
                    ['Windscreen excess', 'as per schedule - (£25 repair)'],
                    ['Driving other cars', 'check with UW - can be offered for 25+'],
                    ['EU cover', '30 days at min cover'],
                ],
                'documents' => [
                    ['New business documents', 'DL - ALL drivers / Summaries - ALL drivers / NCB if advised / Tracker cert - If END applies'],
                ],
                'notes' => [
                    ['Benefits', 'Will look at Range Rovers giving experience and good risk. Will look at MV and FL'],
                    ['Processing', 'Manual'],
                ],
            ], [
                'Commission is stored as written (NET RATED - 12.5%).',
                'The 12-month licence requirement is guidance. The quotation stores licence duration and a separate unit, so it is not treated as an automatic exclusion.',
                'League and part-time sport exclusions stay as guidance.',
                'The email cell includes the spelling underwritting@mtorwrite.co.uk. It is kept as written.',
            ], [
                $this->rule('min-age', 'age', 'minimum', '21', 'outside_appetite', 'The matrix states a minimum age of 21.', 'Age: 21+'),
                $this->rule('provisional', 'licence', 'not_accepted', 'provisional', 'outside_appetite', 'Provisional licences are not accepted under the configured criteria.', 'Licence type: Will look at all apart from provisional.'),
            ], 'YES (Manual)', 'NET RATED - 12.5%', 'Manual', 'Will look at Range Rovers giving experience and good risk. Will look at MV and FL'),

            $this->scheme('ers', 'ERS', 'D', 'TRANSFER', 'ERS', null, false, false, [
                'contacts' => [
                    ['Contact numbers', '0333 2412445. OPS-03300539157. VENTURA- 0345 602 5801. Comercial - 0345 6003 893. Retail - 03456025801. Telephone: 0345 600 3893'],
                    ['Contact emails', "sports-entertainment@ers.com, prestige@ers.com, then 'CC' jodie.carter@ers.com gary.tuppen@ers.com sam.preaver@ers.com"],
                    ['Claims numbers', '0330 123 5992 / WS - 0345 602 3378 (new claims other than Agri & Prestige) - FNOL.Motor@ers.com (for Agriculture) - agriculturefnol@ers.com (for prestige) - prestigeclaims@ers.com (Existing claims correspondence other than Prestige) - claims@ers.com (Prestige existing claims correspondence)- prestigeclaims@ers.com'],
                ],
                'appetite' => [
                    ['Age', '18+ (21+ for footballers)'],
                    ['Occupations excluded', 'None'],
                    ['Drivers', 'Insurered and 4 named drivers.Any driver'],
                    ['Licence type', 'all licenses apart from Provisional. Footballers 21+ min residencey 12 months, licence lengh 3 years Max value 75k, 25-29 licence lenmgh 4 years, 30+ licnce lengh 5 years.'],
                    ['Convictions', 'Bespoke'],
                    ['Claims', 'Bespoke'],
                    ['Exclusions / extra information', 'Any risk with less than 12 months driving experience - no quote. Nothing over 15kmiles. Will NOW look at standalone RR\'s'],
                ],
                'terms' => [
                    ['Cancellation', 'pro-rata'],
                    ['Windscreen excess', '125'],
                    ['Driving other cars', 'Check quote document for the endorsement to say excluded'],
                    ['Fees', '£56 canx fee from ERS'],
                    ['EU cover', 'Unlimited and will mirror the cover in the UK'],
                ],
                'documents' => [
                    ['New business documents', 'DL - ALL drivers / Summaries - ALL drivers / NCB if advised / Tracker cert - If END applies'],
                    ['Renewal documents', 'DL for PH ONLY'],
                ],
                'notes' => [
                    ['Benefits', 'Driving other cars (Please check quote to see if this is allowed) Agreed Value (Please check quote for this) Ability to choose own repairer, unlimited EU cover. A+ rated insurer'],
                    ['Intro', 'Fleet experience or sponsored cars'],
                    ['Processing', 'Manual'],
                ],
            ], [
                'The age bands for footballer licence length and the £75,000 value note are conditional. They stay as guidance.',
                'Nothing over 15kmiles is kept as written and is not treated as a 15,000-mile exclusion.',
                'Less than 12 months driving experience is a clear minimum and is the only experience rule created.',
            ], [
                $this->rule('min-age', 'age', 'minimum', '18', 'outside_appetite', 'The matrix states a minimum age of 18.', 'Age: 18+ (21+ for footballers)'),
                $this->rule('footballer-age', 'age', 'minimum', '21', 'outside_appetite', 'The matrix states footballers must be 21 or older.', 'Age: 18+ (21+ for footballers)', ['field' => 'sporting_profession', 'value' => 'Footballer']),
                $this->rule('experience', 'experience', 'minimum_months', '12', 'outside_appetite', 'The matrix says a risk with less than 12 months driving experience is not quoted.', 'Exclusions / extra information: Any risk with less than 12 months driving experience - no quote.'),
            ], 'Yes (Manual)', '0.15', 'Manual', 'Driving other cars (Please check quote to see if this is allowed) Agreed Value (Please check quote for this) Ability to choose own repairer, unlimited EU cover. A+ rated insurer'),

            $this->scheme('somerset-bridge', 'Somerset Bridge', 'E', 'MAKE LIVE', 'Somerset Bridge', null, false, true, [
                'contacts' => [
                    ['Contact numbers', '07956762167-Dave Gay, override number is 03447765723'],
                    ['Contact emails', 'david.gay@sbgl.co.uk & enquiries@platoinsurance.co.uk'],
                    ['Claims numbers', 'AD & WS-0344 840 9500'],
                ],
                'appetite' => [
                    ['Age', '20+ (can look at 19) - 65'],
                    ['Occupations excluded', 'Jockeys/ Horse racing, Non-Sport. Foster parents (poor claims history). NO 7 SEATERS'],
                    ['Drivers', 'Insurerd and 4 named drivers'],
                    ['Licence type', 'License must be held one year. Or at least 6 months refer to Dave Gay, No international, Must be 20 years old or older. Will take EU'],
                    ['Convictions', 'Bespoke'],
                    ['Claims', 'Bespoke'],
                    ['Exclusions / extra information', 'International license, Vehicles over £80,000. Minimum value on cars now £3,000. No bonus protection and no driving other cars extention on policies, reject if client isnt an owner or keeper of vehicle. Will not cover Northern Ireland.'],
                    ['Thrifty cars', 'No'],
                    ['Intro', '05/06 - Dave advised has never mirrored bonus even if 1st car with them already'],
                ],
                'terms' => [
                    ['Cancellation', 'pro-rata. £50 CNX fee from Watford'],
                    ['Excess', 'Young driver xs £300 under 21 / £200 for 21-24'],
                    ['Windscreen excess', '75'],
                    ['Driving other cars', 'None'],
                    ['EU cover', '30 days cover same cover as insurance CERT'],
                ],
                'documents' => [
                    ['New business documents', 'DL - ALL drivers / Summaries - ALL drivers / NCB if advised / Tracker cert - If END applies'],
                    ['Renewal documents', 'DL / My licence / Tracker cert if required'],
                ],
                'notes' => [
                    ['Benefits', 'Backed by Arch A rated paper NCB Step back process is VERY unique - check PW- Vandalisim promise, if you have a crim ref and reported it to police for vandalism, ncb and excess will not be affected.'],
                    ['Processing', 'EDI'],
                ],
            ], [
                'Age is not an automatic exclusion. The cell says 20+ and also says 19 can be looked at, while another cell says the driver must be 20 or older.',
                'A one-year licence, a six-month referral, seven-seat vehicles, owner or keeper, and bonus protection stay as guidance.',
                'The contact-number cell includes an override number, so agents do not see that cell.',
                'Commission is stored as written (0.15).',
            ], [
                $this->rule('min-value', 'vehicle_value', 'minimum', '3000', 'outside_appetite', 'The matrix states a minimum car value of £3,000.', 'Exclusions / extra information: Minimum value on cars now £3,000'),
                $this->rule('max-value', 'vehicle_value', 'maximum', '80000', 'outside_appetite', 'The matrix excludes vehicles over £80,000.', 'Exclusions / extra information: Vehicles over £80,000'),
                $this->rule('international', 'licence', 'not_accepted', 'international', 'outside_appetite', 'International driving licences are not accepted under the configured criteria.', 'Licence type: No international'),
                $this->rule('northern-ireland', 'geography', 'excluded_prefix', 'BT', 'outside_appetite', 'Northern Ireland risks are excluded under the configured criteria.', 'Exclusions / extra information: Will not cover Northern Ireland.'),
            ], "YES - DO NOT CALL BETWEEN 9:30 and 10:00 OR 4 - 4:30. Override code is 'davegay'", '0.15', 'EDI', 'Backed by Arch A rated paper NCB Step back process is VERY unique - check PW- Vandalisim promise, if you have a crim ref and reported it to police for vandalism, ncb and excess will not be affected.'),

            $this->scheme('sabre', 'Sabre', 'F', 'MAKE LIVE', 'Sabre', null, false, true, [
                'contacts' => [
                    ['Contact numbers', '0330 024 4699 Agency number is 12632'],
                    ['Contact emails', 'underwriting@sabre.co.uk Policy.operations@sabre.co.uk'],
                    ['Claims numbers', '0330 024 8000'],
                ],
                'appetite' => [
                    ['Age', '17+'],
                    ['Occupations excluded', 'Currently not taking anything sports related'],
                    ['Drivers', 'Insurerd and 4 named drivers'],
                    ['Licence type', 'All license Types'],
                    ['Convictions', 'Screen rated'],
                    ['Claims', 'Screen Rated'],
                    ['Exclusions / extra information', 'MUST have GE for guarenteed rate'],
                    ['Thrifty cars', 'NO'],
                ],
                'terms' => [
                    ['Cancellation', 'pro-rata'],
                    ['Windscreen excess', '75'],
                    ['Driving other cars', 'None'],
                    ['EU cover', '13 weeks'],
                ],
                'documents' => [
                    ['New business documents', 'DL - ALL drivers / Summaries - ALL drivers / NCB if advised / Tracker cert - If END applies'],
                    ['Renewal documents', 'DL / My licence / Tracker cert if required'],
                ],
                'notes' => [
                    ['Benefits', 'If they quote, they do take the unnapealling risks i.e bad driving history'],
                    ['Processing', 'EDI'],
                ],
            ], [
                '“Currently not taking anything sports related” is operational and is not an automatic occupation exclusion.',
                'Screen-rated claims and convictions are not automatic exclusions.',
                'The guaranteed-rate note stays as guidance.',
                'The contact-number cell includes an agency number, so agents do not see that cell.',
            ], [
                $this->rule('min-age', 'age', 'minimum', '17', 'outside_appetite', 'The matrix states a minimum age of 17.', 'Age: 17+'),
            ], 'NO', '0.1', 'EDI', 'If they quote, they do take the unnapealling risks i.e bad driving history'),

            $this->scheme('markerstudy', 'Markerstudy', 'G', 'MAKE LIVE', 'Markerstudy', null, false, false, [
                'contacts' => [
                    ['Contact numbers', 'Policy OPS 01227284064 / 01732745400. CFORD team - 01245 254088 (CV)'],
                    ['Contact emails', 'quotes@markerstudy.com'],
                    ['Claims numbers', '0344 873 8183'],
                ],
                'appetite' => [
                    ['Age', '17+'],
                    ['Occupations excluded', 'horse racing with high mileage 15k+ and Non-league football'],
                    ['Drivers', 'Insured and 4 named drivers'],
                    ['Licence type', 'All License Types apart from provisional'],
                    ['Convictions', 'Bespoke'],
                    ['Claims', 'bespoke'],
                    ['Exclusions / extra information', 'wont do cars valued over £240,000 Non-League footballers and Sportsman. Non-Sport. Markerstudy will not cover Northern Ireland postcodes. See MS risk sheet for info on decline cars and areas'],
                    ['Thrifty cars', 'REFER'],
                    ['Intro', 'Fleet experience or sponsored cars'],
                ],
                'terms' => [
                    ['Cancellation', 'pro-rata'],
                    ['Windscreen excess', '100'],
                    ['Driving other cars', 'Check Endorsements on quote provided'],
                    ['EU cover', '30 days at minimum cover unless referred (potential up to 90 with higher cover)'],
                ],
                'documents' => [
                    ['New business documents', 'DL - ALL drivers / Summaries - ALL drivers / NCB if advised / Tracker cert - If END applies'],
                    ['Renewal documents', 'My licence'],
                ],
                'notes' => [
                    ['Benefits', 'ENDORSMENTS for VCK - 118 ex doc (under 25 or had a ban), 427 off road parking (individual basis), 158 drink and drugs, 227 limited mileage'],
                    ['Processing', 'EDI'],
                ],
            ], [
                'The override cell records scheme codes RNLINV, MSASILRNL and MSASILMTA. It does not say whether a premium override is allowed.',
                'Non-league football, sportsman, non-sport and the missing risk sheet stay as guidance.',
                'Thrifty is a referral note, not an automatic exclusion.',
            ], [
                $this->rule('min-age', 'age', 'minimum', '17', 'outside_appetite', 'The matrix states a minimum age of 17.', 'Age: 17+'),
                $this->rule('provisional', 'licence', 'not_accepted', 'provisional', 'outside_appetite', 'Provisional licences are not accepted under the configured criteria.', 'Licence type: All License Types apart from provisional'),
                $this->rule('max-value', 'vehicle_value', 'maximum', '240000', 'outside_appetite', 'The matrix says cars valued over £240,000 are not done.', 'Exclusions / extra information: wont do cars valued over £240,000'),
                $this->rule('northern-ireland', 'geography', 'excluded_prefix', 'BT', 'outside_appetite', 'Northern Ireland postcodes are excluded under the configured criteria.', 'Exclusions / extra information: Markerstudy will not cover Northern Ireland postcodes.'),
            ], 'Private car scheme code is RNLINV. Renewal code is MSASILRNL. MTA code is MSASILMTA', '0.12', 'EDI', 'ENDORSMENTS for VCK - 118 ex doc (under 25 or had a ban), 427 off road parking (individual basis), 158 drink and drugs, 227 limited mileage'),

            $this->scheme('aurum', 'Aurum', 'H', 'TRANSFER', 'Aurum', null, false, false, [
                'contacts' => [
                    ['Contact numbers', '0330 1756076'],
                    ['Contact emails', 'enquiry@aurummotor.co.uk if wanting to refer cases, can use this link - https://connect.avivab2b.co.uk/'],
                    ['Claims numbers', 'AD & WS - 0330 175 6072'],
                ],
                'appetite' => [
                    ['Age', '21+ (sports) 30+ (High net worth)'],
                    ['Occupations excluded', 'Non-league/sports not being their main job'],
                    ['Licence type', 'All licences - 12 months'],
                    ['Convictions', 'Bespoke'],
                    ['Claims', 'Decline if has a fault claim in last 3 years'],
                    ['Exclusions / extra information', 'High Net Worth MAX 5k milages. All vehicles over 40k need tracker'],
                ],
                'terms' => [
                    ['Windscreen excess', '100'],
                    ['Driving other cars', 'Can offer with Insured + Spouse'],
                    ['EU cover', 'Unlimited Trips -30 days per trip (sports). 90 days per trip (HNW)'],
                ],
                'documents' => [
                    ['New business documents', 'DL - ALL drivers / Summaries - ALL drivers / NCB if advised / Tracker cert - If END applies'],
                ],
                'notes' => [
                    ['Benefits', 'Full UK and EU Breakdown as per IPID'],
                    ['Processing', 'Manual'],
                ],
            ], [
                'The age cell mixes a sports minimum and a high-net-worth minimum. Neither is an automatic age exclusion.',
                'A fault claim in three years stays as guidance because fault claims are not stored separately.',
                'The 5,000-mile high-net-worth limit stays as guidance because the quotation does not identify that scheme.',
                'The 12-month licence note stays as guidance because the duration unit is stored separately.',
                'The referral link is an Aviva B2B address. The workbook does not state that Aurum is an Aviva scheme.',
            ], [
                $this->rule('tracker', 'tracker', 'required_above', '40000', 'refer', 'Vehicles over £40,000 need a tracker under the configured criteria. Check with the underwriter.', 'Exclusions / extra information: All vehicles over 40k need tracker'),
            ], 'YES (manual)', '0.15', 'Manual', 'Full UK and EU Breakdown as per IPID'),

            $this->scheme('aviva', 'Aviva', 'I', 'MAKE LIVE', 'Aviva', null, false, true, [
                'contacts' => [
                    ['Contact numbers', 'Broker number - 0345 268 2027 ----- 0345 0306990 agency number is 8BC110'],
                    ['Contact emails', 'opsuwadmin@aviva.com'],
                    ['Claims numbers', '0800 678 999'],
                ],
                'appetite' => [
                    ['Age', '21+'],
                    ['Drivers', 'Insured and 4 named drivers'],
                    ['Licence type', 'Full UK (minimum of 1 year) EU (minimum of 1 year) Internation (minimum of 1 year)'],
                    ['Convictions', 'Screen Rated'],
                    ['Claims', 'Screen Rated'],
                    ['Exclusions / extra information', 'NEED TO HAVE BONUS TO QUOTE, Guarenteed rate will be "GE" on OGI screen, must be referred if screen says "RE" refere to email "opsuwadmin@aviva.com" THEY WILL DECLINE SEMI-PRO/PRO FOOTBALLERS'],
                    ['Thrifty cars', 'NO'],
                ],
                'terms' => [
                    ['Cancellation', 'pro-rata'],
                    ['Windscreen excess', '75'],
                    ['EU cover', 'Vans at minimum level in country. Can increase to comp with referal. PC see PW'],
                ],
                'documents' => [
                    ['New business documents', 'DL - ALL drivers / Summaries - ALL drivers / NCB if advised / Tracker cert - If END applies'],
                    ['Renewal documents', 'DL / My licence / Tracker cert if required'],
                ],
                'notes' => [
                    ['Benefits', 'UK based Insurer'],
                    ['Processing', 'EDI'],
                ],
            ], [
                'Licence-country minimums and the bonus, GE and RE notes stay as guidance.',
                'The footballer decline is explicit for semi-professional and professional footballers. The quotation profession is Footballer and does not record amateur status, so the rule stays inactive until a manager approves it.',
                'The contact-number cell includes an agency number, so agents do not see that cell.',
            ], [
                $this->rule('min-age', 'age', 'minimum', '21', 'outside_appetite', 'The matrix states a minimum age of 21.', 'Age: 21+'),
                $this->rule('footballer', 'occupation', 'excluded_value', 'Footballer', 'outside_appetite', 'The matrix says semi-professional and professional footballers are declined.', 'Exclusions / extra information: THEY WILL DECLINE SEMI-PRO/PRO FOOTBALLERS'),
            ], 'NO', '0.1', 'EDI', 'UK based Insurer'),

            $this->scheme('eridge', 'Eridge', 'J', 'MAKE LIVE', 'Eridge', null, false, false, [
                'contacts' => [
                    ['Contact numbers', '0333 2000667'],
                    ['Contact emails', 'info@eridgeunderwriting.com & stevehowell@eridgeunderwriting.com'],
                    ['Claims numbers', '0333 241 9200'],
                ],
                'appetite' => [
                    ['Age', '21 - 79'],
                    ['Occupations excluded', 'Social Media Influencers'],
                    ['Drivers', 'Insured plus 2'],
                    ['Licence type', 'All License types'],
                    ['Convictions', 'Screen Rated'],
                    ['Claims', 'Screen Rated'],
                    ['Exclusions / extra information', 'Max value £80k (anything over 40k requires a tracker), No high profile players, must be resident 10 years plus, enrichment rated. MUST have GE for guarenteed rate'],
                    ['Thrifty cars', 'No'],
                    ['Intro', 'Upon referral'],
                ],
                'terms' => [
                    ['Cancellation', 'pro-rata'],
                    ['Windscreen excess', '75'],
                    ['Driving other cars', 'DOC TPO'],
                    ['EU cover', '60 days at minimum cover / can refer for comp cover'],
                ],
                'documents' => [
                    ['New business documents', 'DL - ALL drivers / Summaries - ALL drivers / NCB if advised / Tracker cert - If END applies'],
                    ['Renewal documents', 'My licence / Tracker cert(if old one was due to expire)'],
                ],
                'notes' => [
                    ['Benefits', 'Driving other cars TPO'],
                    ['Processing', 'EDI'],
                ],
            ], [
                'High-profile players, enrichment rating and the guaranteed-rate note stay as guidance.',
                'Social media influencers are not a sporting profession stored on the quotation, so that exclusion stays as guidance.',
            ], [
                $this->rule('min-age', 'age', 'minimum', '21', 'outside_appetite', 'The matrix states a minimum age of 21.', 'Age: 21 - 79'),
                $this->rule('max-age', 'age', 'maximum', '79', 'outside_appetite', 'The matrix states a maximum age of 79.', 'Age: 21 - 79'),
                $this->rule('max-value', 'vehicle_value', 'maximum', '80000', 'outside_appetite', 'The matrix states a maximum vehicle value of £80,000.', 'Exclusions / extra information: Max value £80k'),
                $this->rule('tracker', 'tracker', 'required_above', '40000', 'refer', 'Vehicles over £40,000 require a tracker under the configured criteria. Check with the underwriter.', 'Exclusions / extra information: anything over 40k requires a tracker'),
                $this->rule('residency', 'residency', 'minimum', '10', 'outside_appetite', 'The matrix says the client must have been resident for 10 years or more.', 'Exclusions / extra information: must be resident 10 years plus'),
            ], 'Yes', '0.1', 'EDI', 'Driving other cars TPO'),

            $this->scheme('close-brothers', 'Close Brothers', 'K', null, 'Close Brothers', null, false, true, [
                'contacts' => [
                    ['Contact numbers', 'COMMISSION CONSENT - 0333 321 6095'],
                    ['Contact emails', 'NORMAL NUMBER - 0333 321 8566'],
                ],
            ], [
                'The workbook has contact details for this column and no appetite rows.',
                'The contact cells are labelled as commission consent and a normal number. Agents do not see them until a manager separates the numbers.',
                'The email cell contains a phone number. It is kept as written.',
            ], [], null, null, null, null),

            $this->scheme('winn-group', 'Winn Group', 'L', null, 'Winn Group', null, false, false, [
                'contacts' => [
                    ['Contact numbers', '0344 776 9487'],
                ],
            ], [
                'The workbook has a contact number for this column and no appetite, email, commission or policy rows.',
            ], [], null, null, null, null),

            $this->scheme('policywise-highway', 'Policywise / Highway Young Driver', 'D', null, null, null, true, false, [
                'contacts' => [
                    ['Contact numbers', '0333 366 0714'],
                    ['Contact emails', 'info@policywise.co.uk'],
                ],
                'appetite' => [
                    ['Age', '17+'],
                    ['Drivers', 'Insured and 4 named drivers'],
                    ['Licence type', 'All License types'],
                    ['Convictions', 'Portal/Manual'],
                    ['Claims', 'Portal/Manual'],
                    ['Exclusions / extra information', 'Ideally the type of car the insurer wants is 1 litres to 1.4litres. No mercedes or BMW unless the client is 21 years old. A good "nice car" Audi A1 Sportback 999cc will quote'],
                ],
                'terms' => [
                    ['Cancellation', 'Pro-Rata'],
                    ['Windscreen excess', '75'],
                    ['Driving other cars', 'None'],
                    ['Thrifty cars', 'No'],
                ],
                'documents' => [
                    ['New business documents', 'N/a'],
                    ['Renewal documents', 'N/a'],
                ],
                'notes' => [
                    ['Benefits', 'Telematics scheme with an app "LV=Telematics" monitors speed, breaking and cornering'],
                    ['Processing', 'Manual'],
                ],
            ], [
                'The column heading is “Policywise/ Highway Young driver”. The workbook does not say which name is the insurer and which is the scheme.',
                'The benefits cell names LV=Telematics. That is not treated as an insurer link.',
                'Vehicle preferences stay as guidance.',
                'Commission was stored in the workbook as the decimal 0.095. It is not confirmed as 9.5%.',
            ], [
                $this->rule('min-age', 'age', 'minimum', '17', 'outside_appetite', 'The matrix states a minimum age of 17.', 'Age: 17+'),
            ], 'YES(manual)', '0.095', 'Manual', 'Telematics scheme with an app "LV=Telematics" monitors speed, breaking and cornering'),

            $this->scheme('first-non-standard', 'First Non Standard', 'E', null, null, null, true, false, [
                'contacts' => [
                    ['Contact numbers', '0204 505 0511'],
                    ['Contact emails', 'nonstandard@firstuw.com'],
                    ['Claims numbers', '0333 305 8120 fulnewclaims@aaconline.co.uk'],
                ],
                'appetite' => [
                    ['Age', '25-79'],
                    ['Occupations excluded', 'Premier league football'],
                    ['Drivers', 'Insured and 4 named drivers must be 25+'],
                    ['Licence type', 'UK/EU licence (minimum 3 years)'],
                    ['Convictions', 'minimum of 6 points'],
                    ['Claims', '3 or more claims in 5 years'],
                    ['Intro', 'available if NCB elsewhere'],
                ],
                'terms' => [
                    ['Cancellation', 'unknown'],
                    ['Windscreen excess', '100'],
                    ['Thrifty cars', 'NO'],
                ],
                'documents' => [
                    ['New business documents', 'My licence check PRIOR inception / NCB / UB or proof of address last 3 months'],
                ],
                'notes' => [
                    ['Processing', 'Manual'],
                ],
            ], [
                'The email domain is firstuw.com. The workbook does not say this column is a First Underwriting scheme, so no insurer link is created.',
                'Premier-league football, named-driver age, licence country, claim counts and “minimum of 6 points” stay as guidance. The points wording does not say whether six points are accepted or declined.',
            ], [
                $this->rule('min-age', 'age', 'minimum', '25', 'outside_appetite', 'The matrix states a minimum age of 25.', 'Age: 25-79'),
                $this->rule('max-age', 'age', 'maximum', '79', 'outside_appetite', 'The matrix states a maximum age of 79.', 'Age: 25-79'),
            ], 'YES (manual)', '0.1', 'Manual', null),

            $this->scheme('first-pc-edi', 'First PC EDI', 'F', null, null, null, true, false, [
                'contacts' => [
                    ['Contact numbers', '0333 305 8110 - partial key overrides'],
                    ['Contact emails', 'david.larkby@firstuw.com'],
                    ['Claims numbers', '0333 3058120 (24 hour)'],
                ],
                'appetite' => [
                    ['Age', '21+'],
                    ['Occupations excluded', 'Jockeys / High profile international rugby / High tier footballers'],
                    ['Intro', 'Will advise in workings'],
                ],
                'terms' => [
                    ['Windscreen excess', '£100 (£25 repair)'],
                    ['Driving other cars', 'Will advise in workings'],
                    ['EU cover', '30 days at minimum cover (can refer for more but will be AP)'],
                ],
                'notes' => [
                    ['Benefits', '£100,000 legal cover as per policy wording'],
                    ['Processing', 'EDI'],
                    ['Override', 'PC117 YES EDI'],
                ],
            ], [
                'The email domain is firstuw.com and the override cell says PC117 YES EDI. Neither states a parent insurer, so no insurer link is created.',
                'The contact number mentions partial key overrides, so agents do not see that cell.',
                'Jockeys, high-profile rugby and high-tier football stay as guidance.',
            ], [
                $this->rule('min-age', 'age', 'minimum', '21', 'outside_appetite', 'The matrix states a minimum age of 21.', 'Age: 21+'),
            ], 'PC117 YES EDI', '0.125', 'EDI', '£100,000 legal cover as per policy wording'),

            $this->scheme('first-prestige', 'First Underwriting Prestige', 'G', null, 'First Underwriting', 'Prestige', true, false, [
                'contacts' => [
                    ['Contact numbers', '0204 505 0511'],
                    ['Contact emails', 'prestige@firstuw.com'],
                    ['Claims numbers', '0333 305 8120 fulnewclaims@aaconline.co.uk'],
                ],
                'appetite' => [
                    ['Age', '25-79'],
                    ['Occupations excluded', 'Footballers'],
                    ['Drivers', 'Insured and 4 named drivers'],
                    ['Licence type', 'UK licence (minimum 5 years)'],
                    ['Convictions', '2 Non-fault claim per policy or 1 fault (dependant on circumstances) Else not acceptable.'],
                    ['Claims', 'No more than 3 points on licence. (BA,CD40-90, DD60-90, DG, UT, TT NOT acceptable'],
                    ['Exclusions / extra information', 'Needs 12 months driving as a minimum, Will not quote if client has anymore then 2 fault claims in 3 years, will not cover anyone in Northern Ireland, Jersey or Isle of White'],
                ],
                'terms' => [
                    ['Cancellation', 'Pro- Rata'],
                    ['Windscreen excess', '100'],
                    ['Driving other cars', 'Prestige offer DOC comp'],
                    ['EU cover', '60 days at minimum cover'],
                    ['Thrifty cars', 'NO'],
                ],
                'documents' => [
                    ['New business documents', 'NCB / Tracker cert if required'],
                    ['Renewal documents', 'Tracker cert if required'],
                ],
                'notes' => [
                    ['Benefits', 'Driving other cars fully comprehensive, agreed valuation policies, like for like courtesy car. UK based insurer'],
                    ['Processing', 'Manual'],
                ],
            ], [
                'The column heading names First Underwriting and the Prestige scheme. That relationship is taken from the heading.',
                'The conviction and claim cells appear to be written against each other’s labels. Both are kept as guidance and are not automatic exclusions.',
                'Fault-claim counts and the 12-month driving note in this column stay as guidance because the same cell mixes them with other conditions.',
                'Isle of Wight is kept as guidance. Its postcodes are not a single prefix.',
                'A UK licence held for five years stays as guidance because the quotation does not store licence country as UK or EU.',
            ], [
                $this->rule('min-age', 'age', 'minimum', '25', 'outside_appetite', 'The matrix states a minimum age of 25.', 'Age: 25-79'),
                $this->rule('max-age', 'age', 'maximum', '79', 'outside_appetite', 'The matrix states a maximum age of 79.', 'Age: 25-79'),
                $this->rule('footballer', 'occupation', 'excluded_value', 'Footballer', 'outside_appetite', 'The matrix lists footballers as an excluded occupation.', 'Occupations excluded: Footballers'),
                $this->rule('northern-ireland', 'geography', 'excluded_prefix', 'BT', 'outside_appetite', 'Northern Ireland risks are excluded under the configured criteria.', 'Exclusions / extra information: will not cover anyone in Northern Ireland'),
                $this->rule('jersey', 'geography', 'excluded_prefix', 'JE', 'outside_appetite', 'Jersey risks are excluded under the configured criteria.', 'Exclusions / extra information: will not cover anyone in Jersey'),
            ], 'YES (manual)', '0.125', 'Manual', 'Driving other cars fully comprehensive, agreed valuation policies, like for like courtesy car. UK based insurer'),

            $this->scheme('highway-telematics', 'Highway Young Driver Telematics', 'H', null, null, null, true, false, [
                'contacts' => [
                    ['Contact emails', 'Andrew.Holloway2@lv.co.uk'],
                    ['Claims numbers', '0800 028 9655'],
                ],
                'appetite' => [
                    ['Occupations excluded', 'Tier 1 and 2 football But can refer players in Scotland (excl Rangers/Celtic)'],
                    ['Drivers', 'Cheaper to name 2x parents'],
                    ['Intro', '10% discount w/e 01-02-2023 CODE: 10%DIS TEMP UNAVAILABLE. 5% discount for parent named driver with THEIR email address CODE: 5%DIS TEMP UNAVAILABLE'],
                ],
                'terms' => [
                    ['Fees', '£50 cancellation. £45.60 removing device'],
                    ['Driving other cars', 'None'],
                    ['EU cover', '90 days'],
                ],
                'documents' => [
                    ['New business documents', 'DL / My licence / NCB / Tracker cert if required'],
                    ['Renewal documents', 'DL / My licence / NCB / Tracker cert if required'],
                ],
                'notes' => [
                    ['Benefits', '10% load (pro rata) when passes test mid term. Marmalade price match'],
                    ['Processing', 'EDI'],
                    ['Override', 'YES. SportsMatch for marmalade price match - TEMP UNAVAILABLE'],
                ],
            ], [
                'The contact email uses lv.co.uk. The workbook does not state that this scheme belongs to LV or Allianz, so no insurer link is created.',
                'There is no age cell in this column.',
                'Football tier, parent drivers and the unavailable discount codes stay as guidance. The discount dates are in the past and the cell says temporarily unavailable.',
            ], [], 'YES. SportsMatch for marmalade price match - TEMP UNAVAILABLE', null, 'EDI', '10% load (pro rata) when passes test mid term. Marmalade price match'),
        ];
    }

    /**
     * Notes that are not appetite rules and are not attached to one insurer column.
     *
     * @return array<int, array<string, mixed>>
     */
    public function workbookNotes(): array
    {
        return [
            [
                'source_key' => 'hbr:private_car:note:temporary-cover',
                'sensitive' => true,
                'body' => 'Temp cover option, not done in house, direct to Riviera website. MUST put occupation as Athlete. GoShorty. 01625800147 - James (Direct). James.griffiths@goshorty.co.uk. AXA BROKER NUMBER 03300246883 - SECTION 5 SHOWS IF THEY WOULD HAVE doc.',
            ],
            [
                'source_key' => 'hbr:private_car:note:lv-override',
                'sensitive' => true,
                'body' => 'LV override - 08006783048',
            ],
            [
                'source_key' => 'hbr:private_car:note:rydersure',
                'sensitive' => true,
                'body' => 'Rydersure - 0344 8004314, 8211 - agency',
            ],
        ];
    }

    /**
     * Source Coding sheet. This is lead-source guidance, not insurer appetite.
     *
     * @return array<int, array<string, string>>
     */
    public function leadSources(): array
    {
        return [
            ['Sports association', 'SA', 'Agent code to be added for the association - RPA, WRPA, RLC, PCA, PJA, Pacific Rugby, PLAY', 'The sports association source code should only be used if the client states that they are contacting us following information obtained from their applicable sporting association (the client will need to specifically mention the sports association during the call / contact). Eg I attended an RLC presentation where Allsport were discussed/promoted. Everytime the Sports association sports code is used the call handler should also select the relevant sports association from the agent list.'],
            ['Player agents', 'PA', 'None', 'The call handler should use this code if the client specifically mentions their agent as the source of the introduction. Eg my contact at eSportif mentioned your name and suggested I call you. If any agents refer significant volumes of clients to us, of if we have any financial arrangements with agents we should separately identify them.'],
            ['PPC', 'PPC', 'None', 'The call handler should use this code if we are calling the client following receipt of a web enquiry form which states PPC or alternatively if the client states that they found us following an internet search for insurance'],
            ['SEO', 'SEO', 'None', 'The call handler should use this code if we a calling the client following receipt of a web enquiry form which states SEO'],
            ['Existing client', 'EXI', 'None', 'The call handler should use this code if the client specifically states that they are calling us as a result of a cross sale campaign or simply because they already have another policy, or have previously had a policy with us'],
            ['QNTU', 'QNTU', 'None', 'The call handler should use this code if you are dialling out of QNTU’s/Lapses'],
            ['Club visit', 'CLUB', 'None', 'The call handler should use this code if the client specifically states an Allsport club visit as the source of the introduction or you are calling from a lead generating at a club visit'],
            ['Staff referral/staff business development', 'STAFF', 'None', 'The call handler should use this code if the client specifically states that they are calling us as a result of a referral from a member of the Allsport/Riviera/Cornwall and Devon team'],
            ['Mail Shot', 'MAIL', 'None', 'The call handler should use this code if we are calling the client following receipt of a mail shot or other marketing materials'],
            ['Recommendation', 'REC', 'None', 'The call handler should use this code if the client states that they are calling us as a result of a recommendation and the source of the recommendation is not one of the other sources noted above other examples, previous client, referred from friend'],
            ['Introducer', 'INT', 'Eg: Thrifty- Carbon VIP / Molyneux Associates /Global/ Add as req', 'If an ambassador or introducer, where we have an agreement in place for either.'],
            ['Social media', 'SM', 'None', 'The call handler should use this code if the client states that they are calling us as a result of Twitter, Instagram or Facebook'],
            ['Cross Sale', 'Cross', 'None', 'Cross sale, where you have cross sold'],
        ];
    }

    /**
     * @param  array<string, array<int, array{0: string, 1: string}>>  $sections
     * @param  array<int, string>  $reviewNotes
     * @param  array<int, array<string, mixed>>  $rules
     * @return array<string, mixed>
     */
    private function scheme(string $key, string $name, string $column, ?string $setup, ?string $insurerLabel, ?string $schemeLabel, bool $secondBlock, bool $contactsRestricted, array $sections, array $reviewNotes, array $rules, ?string $override, ?string $commission, ?string $processing, ?string $benefits): array
    {
        $details = [];

        foreach ($sections as $section => $rows) {
            foreach ($rows as $row) {
                $details[$section][] = ['label' => $row[0], 'value' => $row[1]];
            }
        }

        $contactValue = function (string $label) use ($details): ?string {
            foreach ($details['contacts'] ?? [] as $item) {
                if ($item['label'] === $label) {
                    return $item['value'];
                }
            }

            return null;
        };

        return [
            'source_key' => 'hbr:private_car:'.$key,
            'name' => $name,
            'insurer_label' => $insurerLabel,
            'scheme_label' => $schemeLabel,
            'setup_instruction' => $setup,
            'source_column' => $column,
            'source_sheet' => $secondBlock ? 'Private Car (second block)' : 'Private Car',
            'contacts_restricted' => $contactsRestricted,
            'contact_numbers' => $contactValue('Contact numbers'),
            'contact_emails' => $contactValue('Contact emails'),
            'override_notes' => $override,
            'commission' => $commission,
            'processing' => $processing,
            'benefits' => $benefits,
            'details' => $details,
            'review_notes' => $reviewNotes,
            'rules' => $rules,
        ];
    }

    /**
     * @param  array{field: string, value: string}|null  $appliesWhen
     * @return array<string, mixed>
     */
    private function rule(string $key, string $category, string $operator, string $value, string $outcome, string $explanation, string $source, ?array $appliesWhen = null): array
    {
        return [
            'source_key' => $key,
            'category' => $category,
            'operator' => $operator,
            'value' => $value,
            'outcome' => $outcome,
            'explanation' => $explanation,
            'source_text' => $source,
            'applies_when' => $appliesWhen,
        ];
    }
}
