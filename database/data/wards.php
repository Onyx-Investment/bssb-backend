<?php

/*
| Bauchi State wards (INEC registration areas), keyed by LGA code.
| Source: INEC Directory of Polling Units, Bauchi State (revised January 2015), 212 registration areas.
| BASIEC uses 323 wards for council elections; if the Board adopts that list, load it with
| php artisan bsguss:import-wards <file> (columns "LGA" and "Ward"). Existing wards are kept.
*/

return [
    'ALK' => ['Alkaleri', 'Pali', 'Gar', 'Gwaram', 'Maimadi', 'Dan Kungibar', 'Birin/Gigara/Yankari', 'Yuli/Lim', 'Futuk', 'Yalo', 'Gwana/Mansur'],
    'BAU' => ["Majidadi 'A'", "Majidadi 'B'", 'Makama/Sarki Baki', 'Zungur/Liman Katagum', 'Mun/Munsal', 'Dandango/Yamrat', 'Birshi/Miri', 'Kundum/Durum', 'Kangyare/Turwun', 'Galambi/Gwaskwaram', "Dan'iya Hardo", 'Dawaki'],
    'BOG' => ["Bogoro 'A'", "Bogoro 'B'", "Bogoro 'C'", "Bogoro 'D'", "BOI 'A'", "BOI 'B'", "BOI 'C'", "Lusa 'A'", "Lusa 'B'", "Lusa 'C'"],
    'DAM' => ['Garuza', 'Gurbana', 'Dambam', 'Yanda', 'Yame', 'Dagauda', 'Gargawa', 'Zaura', 'Jalam Central', 'Jalam East'],
    'DAR' => ['Darazo', 'Tauya', 'Gabarin', 'Konkiyal', 'Lago', 'Sade', 'Lanzai', 'Yautare', 'Gabciyari', 'Wahu', 'Papa'],
    'DAS' => ['Bagel/Bajar', 'Bundot', 'Bununu Central', 'Bununu South', 'Baraza', 'Dott', 'Durr', 'Polchi', 'Wandi', 'Zumbul/Lukshi'],
    'GAM' => ['Gamawa', 'Kafin Romi', 'Gololo', 'Kubdiya', 'Alagarno/Jadori', 'Tumbi', 'Udubo', 'Tarmasuwa', 'Raga', 'Gadiya', 'Zindi'],
    'GAN' => ['Ganjuwa', 'Gungura', 'Kafin Madaki', 'Kariya', 'Kubi East', 'Kubi West', 'Miya East', 'Miya West', 'Nasarawa North', 'Nasarawa South', 'Yali'],
    'GIA' => ['Chinkani', 'Sabon Sara', 'Doguwa Central', 'Doguwa South', 'Giade', 'Isawa', "Uzum 'A'", "Uzum 'B'", 'Zabi', 'Zirami'],
    'ITA' => ['Itas', 'Mashema', 'Gwarai', 'Abdallawa/Magarya', 'Buzawa', 'Bilkicheri', 'Bambal', 'Gadau', 'Kashuri', 'Zubuki'],
    'JAM' => ["Jama'are 'A'", "Jama'are 'B'", "Jama'are 'C'", "Jama'are 'D'", "Dogon Jeji 'A'", "Dogon Jeji 'B'", "Dogon Jeji 'C'", 'Hanafari', 'Galdimari', 'Jurara'],
    'KAT' => ['Tsakuwa Kofar Gabas/Kofar Kuka', 'Nasarawa Bakin Kasuwa', 'Madangala', 'Madara', 'Buskuri', 'Ragwam/Magonshi', 'Gambaki/Bidir', 'Chinade', 'Bulkachuwa/Dagaro', 'Yayu', 'Madachi/Gangai'],
    'KIR' => ['Badara', 'Bara', "Beni 'A'", "Beni 'B'", 'Dewu Central', 'Dewu East', 'Kirfi', 'Shango', 'Tubule', 'Wanka'],
    'MIS' => ['Zadawa', 'Beti', 'Jarkasa', 'Kukadi/Gundari', 'Ajilin/Gugulin', 'Tofu', 'Hardawa', 'Sarma/Akuyam', 'Sirko', 'Gwaram'],
    'NIN' => ['Ningi', 'Dingis', 'Nasaru', 'Jangu', 'Balma', 'Kudu/Yamma', 'Tiffi/Guda', 'Burra/Kyata', 'Sama', 'Bashe', 'Kurmi'],
    'SHI' => ['Andubun', 'Sambuwal', 'Bukul/Bangire', 'Disina', 'Faggo', 'Beli/Gagidaba', 'Kilbori', 'Shira', 'Tsafi', 'Tumfafi', 'Zubo'],
    'TAF' => ["Kardam 'A'", "Kardam 'B'", 'Lere North', 'Lere South', 'Tapshin', 'Wai', 'Ball', 'Bula', 'Dajin', 'Dull', 'Bununu'],
    'TOR' => ['Toro/Tulai', 'Tilden Fulani', 'Ribina', 'Mara/Palama', 'Rauta/Geji', "Jama'a/Zaranda", 'Lame', 'Wonu', 'Zalau/Rishi', 'Tama', 'Rahama'],
    'WAR' => ['Baima North/West', 'Baima South/East', 'Dagu East', 'Dagu West', 'Gabanga', 'Katanga', 'Ranga', 'Tiyin', 'Tudun Wada East', 'Tudun Wada West'],
    'ZAK' => ['Bursali', 'Katagum', 'Tashena/Gadai', 'Makawa', 'Sakwa', 'Gumai', 'Murmur North', 'Murmur South', 'Alangawari/Kafin/Larabawa', 'Maiwa', 'Mainako'],
];
