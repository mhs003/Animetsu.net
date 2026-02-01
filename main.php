<?php

require_once __DIR__ . '/Animetsu.php';


$provider = new Animetsu();


// Search For an anime
$results = $provider->search("one piece");
print_r($results);



// Get episodes list
// $episodes = $provider->getAnimeEpisodeList("21");
// print_r($episodes);





// Get Streaming informations
// $provider->getStreams(
//     anilistId: "21",
//     episodeNumber: "1",
//     onUpdate: function(array $streams, bool $finished) {
//         print_r($streams);
//         echo "\n--------------\n";
//     },
//     dub: true
// );
