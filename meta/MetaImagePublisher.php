<?php
/**
 * MetaImagePublisher
 *
 * A wrapper class for publishing image posts (single or multiple images) with text
 * content to a Facebook Page and an Instagram Business Account via the Meta Graph API.
 *
 * - Facebook: single image -> /photos ; multiple images -> upload each photo (published=false),
 *   then create a /feed post with attached_media.
 * - Instagram: single image -> create media container + publish ;
 *   multiple images -> create carousel item containers, create a CAROUSEL container, then publish.
 */
namespace App\Libs\meta;

class MetaImagePublisher
{
    /** @var string Page access token with required permissions */
    private string $accessToken;

    /** @var string Facebook Page ID */
    private string $pageId;

    /** @var string Instagram Business Account ID */
    private string $igUserId;

    /** @var string Graph API version */
    private string $graphVersion;

    /** @var array Stores the last error messages per platform */
    private array $lastError = [];

    /**
     * Constructor.
     *
     * @param string $accessToken  Page access token
     *                             (requires pages_manage_posts, instagram_content_publish, etc.)
     * @param string $pageId       Facebook Page ID
     * @param string $igUserId     Instagram Business Account ID
     * @param string $graphVersion Graph API version (default: v26.0)
     */
    public function __construct(
        string $accessToken,
        string $pageId,
        string $igUserId,
        string $graphVersion = 'v26.0'
    ) {
        $this->accessToken  = $accessToken;
        $this->pageId       = $pageId;
        $this->igUserId     = $igUserId;
        $this->graphVersion = $graphVersion;
    }

    /**
     * Publish to both Facebook Page and Instagram in one call.
     *
     * Each platform is handled independently: a failure on one platform
     * does not prevent the other from being published.
     *
     * @param string $message   Text content (e.g. your property listing copy)
     * @param array  $imageUrls Array of publicly accessible image URLs
     * @return array ['facebook' => [...], 'instagram' => [...]]
     */
    public function publish(string $message, array $imageUrls): array
    {
        $result = [
            'facebook'  => ['success' => false, 'response' => null],
            'instagram' => ['success' => false, 'response' => null],
        ];

        // 1. Publish to Facebook Page
        try {
            $fbResponse = $this->publishToFacebook($message, $imageUrls);
            $result['facebook'] = [
                'success'  => isset($fbResponse['id']),
                'response' => $fbResponse,
            ];
        } catch (Exception $e) {
            $result['facebook'] = [
                'success'  => false,
                'response' => $e->getMessage(),
            ];
            $this->lastError['facebook'] = $e->getMessage();
        }

        // 2. Publish to Instagram
        try {
            $igResponse = $this->publishToInstagram($message, $imageUrls);
            $result['instagram'] = [
                'success'  => isset($igResponse['id']),
                'response' => $igResponse,
            ];
        } catch (Exception $e) {
            $result['instagram'] = [
                'success'  => false,
                'response' => $e->getMessage(),
            ];
            $this->lastError['instagram'] = $e->getMessage();
        }

        return $result;
    }

    /**
     * Publish to a Facebook Page (supports single or multiple images).
     *
     * Single image: post directly to /photos with the message.
     * Multiple images: upload each photo with published=false to obtain a media_fbid,
     * then create a /feed post with attached_media.
     *
     * @param string $message
     * @param array  $imageUrls
     * @return array API response
     * @throws Exception
     */
    
    private function getFacebookUserInfo(string $accessToken): array
    {
        $url = sprintf(
            'https://graph.facebook.com/%s/me?fields=%s&access_token=%s',
            $this->graphVersion,
            urlencode('id,name,access_token'),
            urlencode($this->accessToken)
        );

        $ch = curl_init();

        curl_setopt_array($ch, [
            CURLOPT_URL            => $url,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CUSTOMREQUEST  => 'GET',
            CURLOPT_HEADER         => true,   // equivalent to curl -i
            CURLOPT_TIMEOUT        => 30,
        ]);

        $response = curl_exec($ch);

        if ($response === false) {
            $error = curl_error($ch);
            curl_close($ch);
            throw new RuntimeException('cURL error: ' . $error);
        }

        $httpCode    = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $headerSize  = curl_getinfo($ch, CURLINFO_HEADER_SIZE);

        curl_close($ch);

        $body    = substr($response, $headerSize);

        return json_decode($body, true);
    }
    
    private function publishToFacebook(string $message, array $imageUrls): array
    {
        $userInfo = $this->getFacebookUserInfo($this->accessToken);
        
        if(!empty($userInfo['access_token'])) {
            // Single image: publish as a photo post directly
            if (count($imageUrls) === 1) {
                return $this->request(
                    "https://graph.facebook.com/{$this->graphVersion}/{$this->pageId}/photos",
                    [
                        'url'          => $imageUrls[0],
                        'message'      => $message,
                        'access_token' => $userInfo['access_token'],
                    ]
                );
            }

            // Multiple images: upload each photo first to get media_fbid
            $mediaFbids = [];
            foreach ($imageUrls as $url) {
                $uploadRes = $this->request(
                    "https://graph.facebook.com/{$this->graphVersion}/{$this->pageId}/photos",
                    [
                        'url'          => $url,
                        'published'    => 'false', // Upload only, do not publish yet
                        'access_token' => $userInfo['access_token'],
                    ]
                );

                if (!isset($uploadRes['id'])) {
                    throw new \Exception(
                        'Facebook image upload failed: ' . json_encode($uploadRes, JSON_UNESCAPED_UNICODE)
                    );
                }

                // Required nested structure: [{"data": {"media_fbid": "..."}}]
                $mediaFbids[] = ['media_fbid' => $uploadRes['id']];
            }

            // Create the multi-image feed post
            return $this->request(
                "https://graph.facebook.com/{$this->graphVersion}/{$this->pageId}/feed",
                [
                    'message'        => $message,
                    'attached_media' => json_encode($mediaFbids),
                    'access_token'   => $userInfo['access_token'],
                ]
            );
        }
        
        return [];
    }

    /**
     * Publish to Instagram (single image directly, multiple images as a carousel).
     *
     * Single image: create a media container, then publish it.
     * Multiple images: create one is_carousel_item container per image,
     * create a CAROUSEL container referencing all children, then publish it.
     *
     * Notes:
     * - Instagram only supports JPEG images.
     * - Image URLs must be publicly accessible (Instagram fetches them server-side).
     * - Carousel images are cropped to the aspect ratio of the first image.
     *
     * @param string $message
     * @param array  $imageUrls
     * @return array API response
     * @throws Exception
     */
    private function publishToInstagram(string $message, array $imageUrls): array
    {
        // Single image
        if (count($imageUrls) === 1) {
            $container = $this->request(
                "https://graph.facebook.com/{$this->graphVersion}/{$this->igUserId}/media",
                [
                    'image_url'    => $imageUrls[0],
                    'caption'      => $message,
                    'access_token' => $this->accessToken,
                ]
            );

            if (!isset($container['id'])) {
                throw new \Exception(
                    'IG container creation failed: ' . json_encode($container, JSON_UNESCAPED_UNICODE)
                );
            }

            return $this->request(
                "https://graph.facebook.com/{$this->graphVersion}/{$this->igUserId}/media_publish",
                [
                    'creation_id'  => $container['id'],
                    'access_token' => $this->accessToken,
                ]
            );
        }

        // Multiple images: carousel flow
        $childrenIds = [];
        foreach ($imageUrls as $url) {
            $childContainer = $this->request(
                "https://graph.facebook.com/{$this->graphVersion}/{$this->igUserId}/media",
                [
                    'image_url'        => $url,
                    'is_carousel_item' => 'true',
                    'access_token'     => $this->accessToken,
                ]
            );

            if (!isset($childContainer['id'])) {
                throw new \Exception(
                    'IG child container creation failed: ' . json_encode($childContainer, JSON_UNESCAPED_UNICODE)
                );
            }
            $childrenIds[] = $childContainer['id'];
        }

        // Create the carousel container referencing all children
        $carouselContainer = $this->request(
            "https://graph.facebook.com/{$this->graphVersion}/{$this->igUserId}/media",
            [
                'media_type'   => 'CAROUSEL',
                'children'     => implode(',', $childrenIds),
                'caption'      => $message,
                'access_token' => $this->accessToken,
            ]
        );

        if (!isset($carouselContainer['id'])) {
            throw new \Exception(
                'IG carousel container creation failed: ' . json_encode($carouselContainer, JSON_UNESCAPED_UNICODE)
            );
        }

        // Publish the carousel container
        return $this->request(
            "https://graph.facebook.com/{$this->graphVersion}/{$this->igUserId}/media_publish",
            [
                'creation_id'  => $carouselContainer['id'],
                'access_token' => $this->accessToken,
            ]
        );
    }

    /**
     * Generic cURL POST request helper.
     *
     * @param string $url
     * @param array  $data
     * @return array Decoded JSON response
     * @throws Exception on cURL error or API error
     */
    private function request(string $url, array $data): array
    {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => http_build_query($data),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_TIMEOUT        => 60,
        ]);

        $response = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);

        if (curl_errno($ch)) {
            $error = curl_error($ch);
            curl_close($ch);
            throw new \Exception("cURL error: {$error}");
        }
        curl_close($ch);

        $decoded = json_decode($response, true);

        if ($httpCode >= 400 || isset($decoded['error'])) {
            $errMsg = $decoded['error']['message'] ?? $response;
            throw new \Exception("API error (HTTP {$httpCode}): {$errMsg}");
        }

        return $decoded ?? [];
    }

    /**
     * Get the last error messages recorded per platform.
     *
     * @return array
     */
    public function getLastError(): array
    {
        return $this->lastError;
    }
}
