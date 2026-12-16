<?php
    
namespace edencreative\craftflickrgallery\services;

use Craft;
use craft\base\Component;
use craft\elements\Asset;
use craft\fields\Assets as AssetsField;
use craft\helpers\Assets as AssetsHelper;
use craft\helpers\Db;
use edencreative\craftflickrgallery\db\Table;
use edencreative\craftflickrgallery\Plugin;

class AssetsService extends Component {

    /**
     * Save flickr image data as a new asset
     * @param   int         $photoId
     * @param   string      $imageUrl
     * @param   string|null $filename   the filename will be pulled from the image url if not provided
     * @param   int|null    $folderId   defaults to the import location defined in the site settings
     * @param   array       $flickrParams   optional. Any additional params to save to the flickr assets db (album, album_id)
     * @param   array       $metadata   optional. Include things like title, description, tags
     * @return  Asset
     * @throws  Exception
     */
    public function saveFlickrImageAsAsset(int $photoId, string $imageUrl, ?string $filename = null, ?int $folderId = null, array $flickrParams = [], array $metadata = []): Asset {

        if (!$filename) {
            $path = parse_url($imageUrl, PHP_URL_PATH);
            if (!is_string($path) || $path === '') {
                throw new \InvalidArgumentException('Cannot determine a filename from the Flickr image URL');
            }
            $filename = basename($path);
        }
        if (!$folderId) $folderId = $this->getImportLocationFolderId();

        $tempPath = Craft::$app->getPath()->getTempPath() . '/' . $filename;

        try {
            // Flickr's CDN returns 403 Forbidden for requests without a User-Agent
            // header, so download via Guzzle instead of file_get_contents()
            Craft::createGuzzleClient()->request('GET', $imageUrl, ['sink' => $tempPath]);
        } catch (\Throwable $e) {
            Plugin::error("Failed to download Flickr image $imageUrl: " . $e->getMessage());
            throw new \Exception("Failed to download Flickr image", 500, $e);
        }

        $asset = new Asset([
            'title' => $metadata['title'] ?? null,
            'tempFilePath' => $tempPath,
            'filename' => $filename,
            'newFolderId' => $folderId,
        ]);

        // title is not allowed for setting custom field values
        unset($metadata['title']);
        $asset->setFieldValues($metadata);


        if (!Craft::$app->elements->saveElement($asset)) {
            Craft::error('Failed to save asset: ' . print_r($asset->getErrors(), true));
            Plugin::error('Failed to save asset: ' . print_r($asset->getErrors(), true));
            throw new \Exception("Failed to save Flickr asset", 500);
        }

        $albumName = $flickrParams['album'] ?? null;
        if (!is_string($albumName)) $albumName = null;

        $albumId = intval($flickrParams['album_id'] ?? null) ?: null;

        // add to our flickr assets db
        Db::insert(Table::FLICKR_ASSETS, [
            'id' => $asset->id,
            'photo_id' => $photoId,
            'album' => $albumName,
            'album_id' => $albumId,
            'import_size' => $flickrParams['import_size'] ?? 'original'
        ]);

        return $asset;

    }

    /**
     * @param   string|null $subfolder  optional subpath from the import folder defined in the settings
     * @return  int
     */
    public function getImportLocationFolderId(?string $subfolder = ""): int {

        $subfolder = AssetsHelper::prepareAssetName($subfolder, false);

        // Get settings from site ID
        $settingsData = Plugin::$plugin->siteSettings;

        $path = $settingsData->flickrAssetImportPathSubpath . '/' . $subfolder;

        $pseudoField = new AssetsField([
            'name' => 'Flickr Gallery Site Settings Upload Location Field',
            'defaultUploadLocationSource' => $settingsData->flickrAssetImportPathSource,
            'defaultUploadLocationSubpath' => $path
        ]);

        $folderId = $pseudoField->resolveDynamicPathToFolderId();

        return $folderId;
    }

}