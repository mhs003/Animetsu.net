<?php

class Animetsu
{
    private const API_BASE     = 'https://backend.animetsu.cc/api/anime';
    private const ANILIST_GRAPHQL = 'https://graphql.anilist.co';
    private const SITE_ORIGIN  = 'https://animetsu.cc';

    private array $headers = [
        'Origin'     => self::SITE_ORIGIN,
        'Referer'    => self::SITE_ORIGIN . '/',
        'User-Agent' => 'Mozilla/5.0 (compatible; Animetsu/1.0; Standalone)',
    ];

    /**
     * Search anime - AniList GraphQL query
     *
     * @return array<int, array{name: string, alias: string, imageUrl: string}>
     */
    public function search(string $query): array
    {
        $gql = <<<'GRAPHQL'
        query Search($query: String) {
            Page {
                media(search: $query, type: ANIME, isAdult: false) {
                    id,
                    idMal,
                    title {
                        english,
                        romaji,
                        native
                    },
                    episodes,
                    averageScore,
                    coverImage {
                        large
                    }
                }
            }
        }
        GRAPHQL;

        $payload = json_encode([
            'query'     => $gql,
            'variables' => ['query' => trim($query)],
        ]);

        try {
            $response = $this->httpPost(self::ANILIST_GRAPHQL, $payload, [
                'Content-Type: application/json',
                'Content-Length: ' . strlen($payload),
            ]);

            $data = json_decode($response, true);

            if (empty($data['data']['Page']['media'])) {
                return [];
            }

            $results = [];
            foreach ($data['data']['Page']['media'] as $item) {
                $name = $item['title']['english'] ?? $item['title']['romaji'] ?? $item['title']['native'] ?? '';
                if ($name === '') {
                    continue;
                }

                $results[] = [
                    'name'     => $name,
                    'alias'    => (string)$item['id'], // Anilist id = alias
                    'imageUrl' => $item['coverImage']['large'] ?? '',
                ];
            }

            return $results;
        } catch (Exception $e) {
            error_log("AniList search failed: " . $e->getMessage());
            return [];
        }
    }

    /**
     * Fetch episode list from animetsu backend using Anilist ID
     *
     * @return array<int, array<string,mixed>>
     * @throws Exception
     */
    public function getAnimeEpisodeList(string $anilistId, bool $dub = false): array
    {
        $url = self::API_BASE . "/eps/$anilistId";

        $json = $this->getJson($url);

        $episodes = [];

        foreach ($json as $item) {
            $epNum = isset($item['number']) ? (int)$item['number'] : null;
            if ($epNum === null) continue;

            $episodes[] = [
                'episodeLink'   => $anilistId,
                'episodeNumber' => $epNum,
                'filler'        => (bool)($item['isFiller'] ?? false),
                'thumbnail'     => $item['image'] ?? null,
                'episodeTitle'  => $item['title'] ?? "Episode $epNum",
                'hasDub'        => true,
                'metadata'      => (string)$epNum,
            ];
        }

        return $episodes;
    }

    /**
     * Get streams - progressive callback style
     *
     * Callback signature: function(array $newStreams, bool $isFinished)
     */
    public function getStreams(
        string $anilistId,
        string $episodeNumber,
        callable $onUpdate,
        bool $dub = false
    ): void {
        $subType = $dub ? 'dub' : 'sub';

        $serversUrl = self::API_BASE . "/servers?id=$anilistId&num=$episodeNumber";
        try {
            $servers = $this->getJson($serversUrl);
        } catch (Exception $e) {
            $onUpdate([], true);
            return;
        }

        if (!is_array($servers) || empty($servers)) {
            $onUpdate([], true);
            return;
        }

        $completed = 0;
        $total     = count($servers);

        foreach ($servers as $server) {
            $serverId = $server['id'] ?? null;
            if (!$serverId) {
                $completed++;
                if ($completed === $total) $onUpdate([], true);
                continue;
            }

            $url = self::API_BASE . "/tiddies?server=$serverId&id=$anilistId&num=$episodeNumber&subType=$subType";

            try {
                $data = $this->getJson($url);

                $sources   = $data['sources']   ?? [];
                $subtitles = $data['subtitles'] ?? [];

                if (empty($sources)) {
                    $completed++;
                    if ($completed === $total) $onUpdate([], true);
                    continue;
                }

                $newStreams = [];

                foreach ($sources as $src) {
                    $quality = trim($src['quality'] ?? '') === 'master'
                        ? 'multi-quality'
                        : ($src['quality'] ?? 'unknown');

                    $subtitleUrl = null;
                    foreach ($subtitles as $sub) {
                        if (isset($sub['lang']) && strcasecmp($sub['lang'], 'English') === 0) {
                            $subtitleUrl = $sub['url'] ?? null;
                            break;
                        }
                    }
                    if (!$subtitleUrl && !empty($subtitles)) {
                        $subtitleUrl = $subtitles[0]['url'] ?? null;
                    }

                    $newStreams[] = [
                        'quality'        => $quality,
                        'url'            => $src['url'] ?? '',
                        'server'         => $serverId,
                        'backup'         => false,
                        'subtitleFormat' => 'VTT',
                        'headers'        => $this->headers,
                        'subtitle'       => $subtitleUrl,
                    ];
                }

                $completed++;
                $onUpdate($newStreams, $completed === $total);
            } catch (Exception $e) {
                $completed++;
                if ($completed === $total) $onUpdate([], true);
            }
        }
    }

    // ────────────────────────────────────────────────
    //   HTTP helpers
    // ────────────────────────────────────────────────

    private function getJson(string $url): array
    {
        $body = $this->httpGet($url);
        $data = json_decode($body, true);

        if (json_last_error() !== JSON_ERROR_NONE || !is_array($data)) {
            throw new Exception("Invalid JSON response from $url");
        }

        return $data;
    }

    private function httpGet(string $url): string
    {
        if (function_exists('curl_init')) {
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_HTTPHEADER     => $this->buildHeaders(),
                CURLOPT_TIMEOUT        => 20,
                CURLOPT_FOLLOWLOCATION => true,
            ]);

            $resp = curl_exec($ch);
            $err  = curl_error($ch);
            unset($ch);

            if ($resp === false) {
                throw new Exception("GET failed: $err");
            }
            return $resp;
        }

        // fallback
        $ctx = stream_context_create([
            'http' => [
                'method'        => 'GET',
                'header'        => implode("\r\n", $this->buildHeaders()),
                'ignore_errors' => true,
                'timeout'       => 20,
            ]
        ]);

        $resp = @file_get_contents($url, false, $ctx);
        if ($resp === false) {
            throw new Exception("GET request failed: $url");
        }
        return $resp;
    }

    private function httpPost(string $url, string $body, array $extraHeaders = []): string
    {
        $allHeaders = array_merge($this->buildHeaders(), $extraHeaders);

        if (function_exists('curl_init')) {
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_POST           => true,
                CURLOPT_POSTFIELDS     => $body,
                CURLOPT_HTTPHEADER     => $allHeaders,
                CURLOPT_TIMEOUT        => 15,
            ]);

            $resp = curl_exec($ch);
            $err  = curl_error($ch);
            unset($ch);

            if ($resp === false) {
                throw new Exception("POST failed: $err");
            }
            return $resp;
        }

        $ctx = stream_context_create([
            'http' => [
                'method'  => 'POST',
                'header'  => implode("\r\n", $allHeaders) . "\r\nContent-Length: " . strlen($body),
                'content' => $body,
                'timeout' => 15,
            ]
        ]);

        $resp = @file_get_contents($url, false, $ctx);
        if ($resp === false) {
            throw new Exception("POST failed: $url");
        }
        return $resp;
    }

    private function buildHeaders(): array
    {
        $lines = [];
        foreach ($this->headers as $k => $v) {
            $lines[] = "$k: $v";
        }
        return $lines;
    }
}
