<?php

declare(strict_types=1);

namespace Kern\Companies\Sources\Portal;

/**
 * A court's name from the code the courts' portal gives for it — the `Institutie` list of its web service: the
 * kind of court run together with the place in capitals, with neither spaces nor diacritics (`TribunalulBRAILA`,
 * `JudecatoriaSECTORUL1BUCURESTI`). Every code that list holds is named here; a code it gains later still reads,
 * spaced and capitalised, if without its diacritics.
 *
 * The code is what a case keeps; the name is read from it when the case is shown, so a name corrected here is
 * corrected everywhere at once.
 */
final class CourtName
{
    /** @var array<string, string> */
    private const KINDS = [
        'Judecatoria' => 'Judecătoria',
        'Tribunalul' => 'Tribunalul',
        'TribunalulComercial' => 'Tribunalul Comercial',
        'TribunalulMilitar' => 'Tribunalul Militar',
        'TribunalulMilitarTeritorial' => 'Tribunalul Militar Teritorial',
        'TribunalulpentruminoriSifamilie' => 'Tribunalul pentru Minori și Familie',
        'CurteadeApel' => 'Curtea de Apel',
        'CurteaMilitaradeApel' => 'Curtea Militară de Apel',
    ];

    /** Codes that are not a kind followed by a place in capitals. @var array<string, string> */
    private const WHOLE = [
        'JudecatoriaDarabani' => 'Judecătoria Darabani',
        'InaltaCurtedeCasatiesiJustitie' => 'Înalta Curte de Casație și Justiție',
    ];

    /** @var array<string, string> */
    private const PLACES = [
        'ADJUD' => 'Adjud',
        'AGNITA' => 'Agnita',
        'AIUD' => 'Aiud',
        'ALBA' => 'Alba',
        'ALBAIULIA' => 'Alba Iulia',
        'ALESD' => 'Aleșd',
        'ALEXANDRIA' => 'Alexandria',
        'ARAD' => 'Arad',
        'ARGES' => 'Argeș',
        'AVRIG' => 'Avrig',
        'BABADAG' => 'Babadag',
        'BACAU' => 'Bacău',
        'BAIADEARAMA' => 'Baia de Aramă',
        'BAIAMARE' => 'Baia Mare',
        'BAILESTI' => 'Băilești',
        'BALCESTI' => 'Bălcești',
        'BALS' => 'Balș',
        'BARLAD' => 'Bârlad',
        'BECLEAN' => 'Beclean',
        'BEIUS' => 'Beiuș',
        'BICAZ' => 'Bicaz',
        'BIHOR' => 'Bihor',
        'BISTRITA' => 'Bistrița',
        'BISTRITANASAUD' => 'Bistrița-Năsăud',
        'BLAJ' => 'Blaj',
        'BOLINTINVALE' => 'Bolintin-Vale',
        'BOTOSANI' => 'Botoșani',
        'BOZOVICI' => 'Bozovici',
        'BRAD' => 'Brad',
        'BRAILA' => 'Brăila',
        'BRASOV' => 'Brașov',
        'BREZOI' => 'Brezoi',
        'BUCURESTI' => 'București',
        'BUFTEA' => 'Buftea',
        'BUHUSI' => 'Buhuși',
        'BUZAU' => 'Buzău',
        'CALAFAT' => 'Calafat',
        'CALARASI' => 'Călărași',
        'CAMPENI' => 'Câmpeni',
        'CAMPINA' => 'Câmpina',
        'CAMPULUNG' => 'Câmpulung',
        'CAMPULUNGMOLDOVENESC' => 'Câmpulung Moldovenesc',
        'CARACAL' => 'Caracal',
        'CARANSEBES' => 'Caransebeș',
        'CARASSEVERIN' => 'Caraș-Severin',
        'CAREI' => 'Carei',
        'CHISINEUCRIS' => 'Chișineu-Criș',
        'CLUJ' => 'Cluj',
        'CLUJNAPOCA' => 'Cluj-Napoca',
        'CONSTANTA' => 'Constanța',
        'CORABIA' => 'Corabia',
        'CORNETU' => 'Cornetu',
        'COSTESTI' => 'Costești',
        'COVASNA' => 'Covasna',
        'CRAIOVA' => 'Craiova',
        'CURTEADEARGES' => 'Curtea de Argeș',
        'DAMBOVITA' => 'Dâmbovița',
        'DEJ' => 'Dej',
        'DETA' => 'Deta',
        'DEVA' => 'Deva',
        'DOLJ' => 'Dolj',
        'DOROHOI' => 'Dorohoi',
        'DRAGASANI' => 'Drăgășani',
        'DRAGOMIRESTI' => 'Dragomirești',
        'DROBETATURNUSEVERIN' => 'Drobeta-Turnu Severin',
        'FAGARAS' => 'Făgăraș',
        'FAGET' => 'Făget',
        'FALTICENI' => 'Fălticeni',
        'FAUREI' => 'Făurei',
        'FETESTI' => 'Fetești',
        'FILIASI' => 'Filiași',
        'FOCSANI' => 'Focșani',
        'GAESTI' => 'Găești',
        'GALATI' => 'Galați',
        'GHEORGHENI' => 'Gheorgheni',
        'GHERLA' => 'Gherla',
        'GIURGIU' => 'Giurgiu',
        'GORJ' => 'Gorj',
        'GURAHONT' => 'Gurahonț',
        'GURAHUMORULUI' => 'Gura Humorului',
        'HARGHITA' => 'Harghita',
        'HARLAU' => 'Hârlău',
        'HARSOVA' => 'Hârșova',
        'HATEG' => 'Hațeg',
        'HOREZU' => 'Horezu',
        'HUEDIN' => 'Huedin',
        'HUNEDOARA' => 'Hunedoara',
        'HUSI' => 'Huși',
        'IALOMITA' => 'Ialomița',
        'IASI' => 'Iași',
        'ILFOV' => 'Ilfov',
        'INEU' => 'Ineu',
        'INSURATEI' => 'Însurăței',
        'INTORSURABUZAULUI' => 'Întorsura Buzăului',
        'JIBOU' => 'Jibou',
        'LEHLIUGARA' => 'Lehliu-Gară',
        'LIESTI' => 'Liești',
        'LIPOVA' => 'Lipova',
        'LUDUS' => 'Luduș',
        'LUGOJ' => 'Lugoj',
        'MACIN' => 'Măcin',
        'MANGALIA' => 'Mangalia',
        'MARAMURES' => 'Maramureș',
        'MARGHITA' => 'Marghita',
        'MEDGIDIA' => 'Medgidia',
        'MEDIAS' => 'Mediaș',
        'MEHEDINTI' => 'Mehedinți',
        'MIERCUREACIUC' => 'Miercurea Ciuc',
        'MIZIL' => 'Mizil',
        'MOINESTI' => 'Moinești',
        'MOLDOVANOUA' => 'Moldova Nouă',
        'MORENI' => 'Moreni',
        'MOTRU' => 'Motru',
        'MURES' => 'Mureș',
        'MURGENI' => 'Murgeni',
        'NASAUD' => 'Năsăud',
        'NEAMT' => 'Neamț',
        'NEGRESTIOAS' => 'Negrești-Oaș',
        'NOVACI' => 'Novaci',
        'ODORHEIULSECUIESC' => 'Odorheiu Secuiesc',
        'OLT' => 'Olt',
        'OLTENITA' => 'Oltenița',
        'ONESTI' => 'Onești',
        'ORADEA' => 'Oradea',
        'ORASTIE' => 'Orăștie',
        'ORAVITA' => 'Oravița',
        'ORSOVA' => 'Orșova',
        'PANCIU' => 'Panciu',
        'PASCANI' => 'Pașcani',
        'PATARLAGELE' => 'Pătârlagele',
        'PETROSANI' => 'Petroșani',
        'PIATRANEAMT' => 'Piatra Neamț',
        'PITESTI' => 'Pitești',
        'PLOIESTI' => 'Ploiești',
        'PODUTURCULUI' => 'Podu Turcului',
        'POGOANELE' => 'Pogoanele',
        'PRAHOVA' => 'Prahova',
        'PUCIOASA' => 'Pucioasa',
        'RACARI' => 'Răcari',
        'RADAUTI' => 'Rădăuți',
        'RADUCANENI' => 'Răducăneni',
        'RAMNICUSARAT' => 'Râmnicu Sărat',
        'RAMNICUVALCEA' => 'Râmnicu Vâlcea',
        'REGHIN' => 'Reghin',
        'RESITA' => 'Reșița',
        'ROMAN' => 'Roman',
        'ROSIORIDEVEDE' => 'Roșiorii de Vede',
        'RUPEA' => 'Rupea',
        'SALAJ' => 'Sălaj',
        'SALISTE' => 'Săliște',
        'SALONTA' => 'Salonta',
        'SANNICOLAULMARE' => 'Sânnicolau Mare',
        'SATUMARE' => 'Satu Mare',
        'SAVENI' => 'Săveni',
        'SEBES' => 'Sebeș',
        'SECTORUL1BUCURESTI' => 'Sectorul 1 București',
        'SECTORUL2BUCURESTI' => 'Sectorul 2 București',
        'SECTORUL3BUCURESTI' => 'Sectorul 3 București',
        'SECTORUL4BUCURESTI' => 'Sectorul 4 București',
        'SECTORUL5BUCURESTI' => 'Sectorul 5 București',
        'SECTORUL6BUCURESTI' => 'Sectorul 6 București',
        'SEGARCEA' => 'Segarcea',
        'SFANTUGHEORGHE' => 'Sfântu Gheorghe',
        'SIBIU' => 'Sibiu',
        'SIGHETUMARMATIEI' => 'Sighetu Marmației',
        'SIGHISOARA' => 'Sighișoara',
        'SIMLEULSILVANIEI' => 'Șimleu Silvaniei',
        'SINAIA' => 'Sinaia',
        'SLATINA' => 'Slatina',
        'SLOBOZIA' => 'Slobozia',
        'SOMCUTAMARE' => 'Șomcuta Mare',
        'STREHAIA' => 'Strehaia',
        'SUCEAVA' => 'Suceava',
        'TARGOVISTE' => 'Târgoviște',
        'TARGUBUJOR' => 'Târgu Bujor',
        'TARGUCARBUNESTI' => 'Târgu Cărbunești',
        'TARGUJIU' => 'Târgu Jiu',
        'TARGULAPUS' => 'Târgu Lăpuș',
        'TARGUMURES' => 'Târgu Mureș',
        'TARGUNEAMT' => 'Târgu Neamț',
        'TARGUSECUIESC' => 'Târgu Secuiesc',
        'TARNAVENI' => 'Târnăveni',
        'TECUCI' => 'Tecuci',
        'TELEORMAN' => 'Teleorman',
        'TIMIS' => 'Timiș',
        'TIMISOARA' => 'Timișoara',
        'TOPLITA' => 'Toplița',
        'TOPOLOVENI' => 'Topoloveni',
        'TULCEA' => 'Tulcea',
        'TURDA' => 'Turda',
        'TURNUMAGURELE' => 'Turnu Măgurele',
        'URZICENI' => 'Urziceni',
        'VALCEA' => 'Vâlcea',
        'VALENIIDEMUNTE' => 'Vălenii de Munte',
        'VANJUMARE' => 'Vânju Mare',
        'VASLUI' => 'Vaslui',
        'VATRADORNEI' => 'Vatra Dornei',
        'VIDELE' => 'Videle',
        'VISEUDESUS' => 'Vișeu de Sus',
        'VRANCEA' => 'Vrancea',
        'ZALAU' => 'Zalău',
        'ZARNESTI' => 'Zărnești',
        'ZIMNICEA' => 'Zimnicea',
    ];

    /** The court a code names; null for none. */
    public static function of(?string $code): ?string
    {
        if ($code === null || $code === '') {
            return null;
        }

        if (isset(self::WHOLE[$code])) {
            return self::WHOLE[$code];
        }

        if (preg_match('/^(.*?)([A-Z]{2}[A-Z0-9]*)$/', $code, $parts) !== 1) {
            return self::spaced($code);
        }

        [, $kind, $place] = $parts;

        return (self::KINDS[$kind] ?? self::spaced($kind)) . ' ' . (self::PLACES[$place] ?? mb_convert_case($place, MB_CASE_TITLE));
    }

    /** A code with no known kind, spaced before each capital: `CurteaNoua` → `Curtea Noua`. */
    private static function spaced(string $code): string
    {
        return (string) preg_replace('/([a-z])([A-Z])/', '$1 $2', $code);
    }
}
