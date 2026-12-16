<?php

/**
 * Radarr Client.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Shared\Arr;

use Phlix\Shared\Security\SecretRedactor;
use RuntimeException;

/**
 * Radarr v3 API client for movie management.
 *
 * ## Subclassing and the path to `final`
 *
 * Not `final` because test doubles extend it on both sides of the wire:
 * `tests/Arr/RadarrClientTest.php::MockableRadarrClient` and
 * `phlix-server/tests/Unit/Server/Arr/CustomFormatSyncerTest` (plus
 * anonymous `new class extends RadarrClient` probes in
 * `AbstractArrClientTest`). The supported seams are {@see ArrClientInterface}
 * and the {@see Transport\ArrTransportInterface}; outside those doubles treat
 * this class as effectively final. Flipping `final` is a BREAKING change to
 * coordinate with phlix-server at a release seam.
 *
 * @package Phlix\Shared\Arr
 * @since 0.4.0
 * @api
 */
class RadarrClient extends AbstractArrClient implements ArrClientInterface
{
    /**
     * {@inheritdoc}
     */
    #[\Override]
    protected function vendorName(): string
    {
        return 'Radarr';
    }

    /**
     * {@inheritdoc}
     */
    #[\Override]
    public function getQueue(): array
    {
        /** @var array<string, mixed> $response Paginated response with keys: records, page, pageSize, totalRecords */
        $response = $this->get('/api/v3/queue');
        return $response;
    }

    /**
     * Returns all tracked movies.
     *
     * @return array<int, array<string, mixed>> Movies list.
     */
    public function getMovies(): array
    {
        /** @var array<int, array<string, mixed>> */
        return $this->get('/api/v3/movie');
    }

    /**
     * Returns a specific movie by its Radarr ID.
     *
     * @param int $radarrId The Radarr movie ID.
     * @return array<string, mixed> Movie data.
     */
    public function getMovieById(int $radarrId): array
    {
        /** @var array<string, mixed> */
        return $this->get('/api/v3/movie/' . $radarrId);
    }

    /**
     * {@inheritdoc}
     */
    #[\Override]
    public function getQualityProfiles(): array
    {
        /** @var array<int, array<string, mixed>> */
        return $this->get('/api/v3/qualityprofile');
    }

    /**
     * Returns all custom formats.
     *
     * @return array<int, array<string, mixed>> Custom formats.
     */
    public function getCustomFormats(): array
    {
        /** @var array<int, array<string, mixed>> */
        return $this->get('/api/v3/customformat');
    }

    /**
     * Creates a new custom format in Radarr.
     *
     * @param array<string, mixed> $payload The custom format payload.
     * @return int The ID of the created custom format.
     */
    public function createCustomFormat(array $payload): int
    {
        $response = $this->post('/api/v3/customformat', $payload);

        return $this->requireCreatedId($response, 'customformat');
    }

    /**
     * Updates an existing custom format in Radarr.
     *
     * @param int $id The custom format ID to update.
     * @param array<string, mixed> $payload The custom format payload.
     * @return bool True on success.
     */
    public function updateCustomFormat(int $id, array $payload): bool
    {
        $this->put('/api/v3/customformat/' . $id, $payload);
        return true;
    }

    /**
     * Deletes a custom format from Radarr.
     *
     * @param int $id The custom format ID to delete.
     * @return bool True on success.
     */
    public function deleteCustomFormat(int $id): bool
    {
        $this->delete('/api/v3/customformat/' . $id);
        return true;
    }

    /**
     * Creates a new quality profile in Radarr.
     *
     * @param array<string, mixed> $payload The quality profile payload.
     * @return int The ID of the created quality profile.
     */
    public function createQualityProfile(array $payload): int
    {
        $response = $this->post('/api/v3/qualityprofile', $payload);

        return $this->requireCreatedId($response, 'qualityprofile');
    }

    /**
     * Extracts the integer `id` a create response must carry.
     *
     * The old `is_numeric ? (int)$id : 0` arm failed two ways:
     * an absent id returned the 0 sentinel, indistinguishable
     * from a real creation, and a json_decode float (12.9) was silently
     * truncated to 12. A create response that does not name its resource is a
     * contract violation and now fails loud; integer-valued strings are the
     * tolerated non-int shape because they name the resource unambiguously.
     *
     * @param array<array-key, mixed> $response Decoded create response.
     * @param string $endpoint Endpoint name carried into the failure message.
     * @throws RuntimeException When the response carries no integer id.
     */
    private function requireCreatedId(array $response, string $endpoint): int
    {
        /** @var mixed $id */
        $id = $response['id'] ?? null;

        if (is_int($id)) {
            return $id;
        }

        if (is_string($id) && preg_match('/^-?\d+$/', $id) === 1) {
            return (int) $id;
        }

        throw new RuntimeException(
            $this->vendorName() . ' ' . $endpoint . ' create response did not carry an integer id'
        );
    }

    /**
     * Updates an existing quality profile in Radarr.
     *
     * @param int $id The quality profile ID to update.
     * @param array<string, mixed> $payload The quality profile payload.
     * @return bool True on success.
     */
    public function updateQualityProfile(int $id, array $payload): bool
    {
        $this->put('/api/v3/qualityprofile/' . $id, $payload);
        return true;
    }

    /**
     * {@inheritdoc}
     */
    #[\Override]
    public function getTagList(): array
    {
        /** @var array<int, array<string, mixed>> */
        return $this->get('/api/v3/tag');
    }

    /**
     * Adds a new movie to Radarr.
     *
     * @param int $tmdbId The TMDB ID (Radarr adds exactly one movie per call).
     * @param int $qualityProfileId The quality profile ID to use.
     * @param string $rootFolder The root folder path.
     * @param bool $monitored Whether to monitor the movie (default true).
     * @param string|null $title Optional movie title (some Radarr builds require it on add).
     * @return array<string, mixed> Created movie data.
     */
    public function addMovie(
        int $tmdbId,
        int $qualityProfileId,
        string $rootFolder,
        bool $monitored = true,
        ?string $title = null
    ): array {
        $payload = [
            'tmdbId' => $tmdbId,
            'qualityProfileId' => $qualityProfileId,
            'rootFolderPath' => $rootFolder,
            'monitored' => $monitored,
            'addOptions' => [
                'monitor' => $monitored ? 'movieOnly' : 'none',
                'searchForMovie' => true,
            ],
        ];
        if ($title !== null && $title !== '') {
            $payload['title'] = $title;
        }

        /** @var array<string, mixed> */
        return $this->post('/api/v3/movie', $payload);
    }

    /**
     * Triggers a download for a movie by marking it as wanted and forcing a search.
     *
     * @param int $movieId The movie ID to trigger download for.
     * @return bool True if successful, false otherwise.
     */
    public function triggerDownload(int $movieId): bool
    {
        try {
            $this->post('/api/v3/command', ['name' => 'MoviesSearch', 'movieIds' => [$movieId]]);
            return true;
        } catch (RuntimeException $e) {
            $this->logger?->warning(
                'Radarr trigger download failed: '
                . SecretRedactor::redact($e->getMessage(), $this->apiKey)
            );
            return false;
        }
    }

    /**
     * {@inheritdoc}
     */
    #[\Override]
    public function testConnection(): bool
    {
        try {
            $response = $this->get('/api/v3/system/status');
            return isset($response['version']);
        } catch (RuntimeException $e) {
            $this->logger?->warning(
                'Radarr connection test failed: '
                . SecretRedactor::redact($e->getMessage(), $this->apiKey)
            );
            return false;
        }
    }
}
