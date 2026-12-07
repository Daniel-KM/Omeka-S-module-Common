<?php declare(strict_types=1);

namespace Common\Stdlib;

use Laminas\Http\PhpEnvironment\RemoteAddress;

/**
 * Shared implementation of MessagePreparerInterface.
 *
 * The host (a controller plugin or a view helper) provides the api, mailer and
 * settings collaborators and the urlFromRoute() primitive, so the same logic
 * runs on both sides.
 *
 * @see \Common\Stdlib\MessagePreparerInterface
 */
trait MessagePreparerTrait
{
    /**
     * @var \Omeka\Api\Manager
     */
    protected $api;

    /**
     * @var \Omeka\Stdlib\Mailer
     */
    protected $mailer;

    /**
     * @var \Omeka\Settings\Settings
     */
    protected $settings;

    /**
     * @var array
     */
    protected $additionalPlaceholders = [];

    /**
     * @var \Common\View\Helper\DefaultSite|null
     */
    protected $defaultSite;

    /**
     * Assemble an absolute (or relative) url from a route, in the host context.
     */
    abstract protected function urlFromRoute(string $route, array $params = [], array $options = []): string;

    public function validateBody(?string $body, int $maxLength = MessagePreparerInterface::DEFAULT_BODY_MAX_LENGTH): array
    {
        $body = trim((string) $body);

        if (!strlen($body)) {
            return [
                'valid' => false,
                'error' => 'Empty message.', // @translate
            ];
        }

        if (mb_strlen($body) > $maxLength) {
            return [
                'valid' => false,
                'error' => 'Too long message.', // @translate
            ];
        }

        return [
            'valid' => true,
            'error' => null,
        ];
    }

    public function validateSubject(?string $subject, int $maxLength = MessagePreparerInterface::DEFAULT_SUBJECT_MAX_LENGTH): array
    {
        $subject = trim((string) $subject);

        // Enforce absolute maximum.
        $maxLength = min($maxLength, MessagePreparerInterface::MAX_SUBJECT_MAX_LENGTH);

        if (mb_strlen($subject) > $maxLength) {
            return [
                'valid' => false,
                'error' => 'Too long subject.', // @translate
            ];
        }

        return [
            'valid' => true,
            'error' => null,
        ];
    }

    public function addPlaceholders(array $placeholders): self
    {
        $this->additionalPlaceholders = array_merge($this->additionalPlaceholders, $placeholders);
        return $this;
    }

    public function clearPlaceholders(): self
    {
        $this->additionalPlaceholders = [];
        return $this;
    }

    public function getCommonPlaceholders(array $context = []): array
    {
        $placeholders = [];

        // IP address.
        $placeholders['ip'] = (new RemoteAddress())->getIpAddress();

        // Main installation info.
        $placeholders['main_title'] = $this->mailer->getInstallationTitle();
        $placeholders['main_url'] = $this->urlFromRoute('top', [], ['force_canonical' => true]);

        // Site info.
        if (!empty($context['site'])) {
            $site = $context['site'];
            $placeholders['site_title'] = $site->title();
            $placeholders['site_url'] = $site->siteUrl(null, true);
            $placeholders['site_slug'] = $site->slug();
        }

        // Current user info.
        if (!empty($context['user'])) {
            $user = $context['user'];
            $placeholders['user_name'] = $user->getName();
            $placeholders['user_email'] = $user->getEmail();
        }

        // Owner/recipient info.
        if (!empty($context['owner'])) {
            $owner = $context['owner'];
            $placeholders['owner_name'] = $owner->name();
            $placeholders['owner_email'] = $owner->email();
            // Aliases for compatibility.
            $placeholders['name'] = $owner->name();
            $placeholders['email'] = $owner->email();
        }

        // Resource info.
        if (!empty($context['resource'])) {
            $resource = $context['resource'];
            $placeholders['resource_id'] = $resource->id();
            $placeholders['resource_title'] = $resource->displayTitle();
            // The site slug is passed explicitly, because there is no current
            // site out of a site request, in particular in a background job.
            try {
                $placeholders['resource_url'] = $resource->siteUrl($this->currentOrDefaultSiteSlug($context), true);
            } catch (\Throwable $e) {
                $placeholders['resource_url'] = '';
            }
            $placeholders['resource'] = $placeholders['resource_url'];
            $placeholders['resource_url_admin'] = $resource->adminUrl(null, true);
            $placeholders['resource_link'] = sprintf(
                '<a href="%1$s">%2$s</a>',
                $placeholders['resource_url'],
                $placeholders['resource_title']
            );
        }

        // Merge with additional placeholders registered by modules.
        $placeholders = array_merge($placeholders, $this->additionalPlaceholders);

        return $placeholders;
    }

    /**
     * Get the slug of the site of the context, else the one of the default site.
     *
     * The slug should be explicit, because there is no current site out of a
     * site request, in particular in a background job or in admin, so the
     * method siteUrl() would fail on the missing route match.
     *
     * @see \Common\View\Helper\DefaultSite
     */
    protected function currentOrDefaultSiteSlug(array $context): ?string
    {
        if (!empty($context['site'])) {
            return $context['site']->slug();
        }

        return $this->defaultSite
            ? ($this->defaultSite)('slug')
            : null;
    }

    public function fillMessage(?string $message, array $placeholders = [], array $context = []): string
    {
        if (empty($message)) {
            return (string) $message;
        }

        // Fix url-encoded braces that may occur in some configs.
        // TODO Remove this fix (and in other places) earlier.
        $message = strtr($message, ['%7B' => '{', '%7D' => '}']);

        // Build complete placeholder list.
        $allPlaceholders = $this->getCommonPlaceholders($context);
        $allPlaceholders = array_merge($allPlaceholders, $placeholders);

        // Add resource property placeholders if a resource is in context.
        if (!empty($context['resource'])) {
            $propertyPlaceholders = $this->getResourcePropertyPlaceholders($message, $context['resource']);
            $allPlaceholders = array_merge($allPlaceholders, $propertyPlaceholders);
        }

        // Add multi-resource placeholders when a list of ids and a site are in
        // context ({resources}, {resources_url}, {resources::term}…).
        if (!empty($context['resource_ids']) && !empty($context['site'])) {
            $matches = [];
            preg_match_all('~\{resources::(?<term>[a-zA-Z0-9_-]+:[a-zA-Z0-9_-]+)\}~m', $message, $matches);
            $ids = is_array($context['resource_ids']) ? $context['resource_ids'] : [$context['resource_ids']];
            $resourcesPlaceholders = $this->getResourcesPlaceholders($ids, $context['site'], array_unique($matches['term'] ?? []));
            $allPlaceholders = array_merge($allPlaceholders, $resourcesPlaceholders);
        }

        // Build replacement array with braces.
        $replace = [];
        foreach ($allPlaceholders as $key => $value) {
            // Only include scalar values.
            if (!is_array($value) && !is_object($value)) {
                $replace['{' . $key . '}'] = (string) $value;
            }
        }

        // Add empty defaults for common placeholders to avoid leftover braces.
        $defaultPlaceholders = [
            '{ip}' => '',
            '{main_title}' => '',
            '{main_url}' => '',
            '{site_title}' => '',
            '{site_url}' => '',
            '{site_slug}' => '',
            '{user_name}' => '',
            '{user_email}' => '',
            '{owner_name}' => '',
            '{owner_email}' => '',
            '{name}' => '',
            '{email}' => '',
            '{resource_id}' => '',
            '{resource_title}' => '',
            '{resource_url}' => '',
            '{resource}' => '',
            '{resource_url_admin}' => '',
            '{resource_link}' => '',
            '{resources}' => '',
            '{resources_ids}' => '',
            '{resources_urls}' => '',
            '{resources_url}' => '',
            '{resources_url_admin}' => '',
            '{resources_links}' => '',
        ];

        // Empty default for any unresolved "{resources::term}" placeholder.
        if (preg_match_all('~\{resources::[a-zA-Z0-9_-]+:[a-zA-Z0-9_-]+\}~m', $message, $unresolved)) {
            foreach ($unresolved[0] as $placeholder) {
                $defaultPlaceholders[$placeholder] ??= '';
            }
        }

        // Empty for unresolved property term "{prefix:local}" placeholder.
        if (preg_match_all('~\{[a-zA-Z][a-zA-Z0-9]*:[a-zA-Z][a-zA-Z0-9_]*\}~m', $message, $unresolvedTerms)) {
            foreach ($unresolvedTerms[0] as $placeholder) {
                $defaultPlaceholders[$placeholder] ??= '';
            }
        }

        $replace += $defaultPlaceholders;

        if (!empty($context['remove_empty_lines'])) {
            $message = $this->removeEmptyLines($message, $replace);
        }

        return strtr($message, $replace);
    }

    /**
     * Remove the lines whose placeholders are all empty, then the headers whose
     * lines are all removed.
     *
     * Only the lines that are a label and values ("Label: {value}") or values
     * only ("{fields}") are removed, so a sentence like "Hello {name}," is
     * kept. A header is a line ending with ":" without placeholder, followed by
     * its lines until an empty line or the end of the message.
     */
    protected function removeEmptyLines(string $message, array $replace): string
    {
        $lines = preg_split('~\R~', $message);
        $removed = [];
        foreach ($lines as $index => $line) {
            if (preg_match_all('~\{[^{}\s]+\}~', $line, $matches)) {
                $text = trim(preg_replace('~\{[^{}\s]+\}~', '', $line));
                if ($text !== '' && substr($text, -1) !== ':') {
                    continue;
                }
                $removed[$index] = true;
                foreach ($matches[0] as $placeholder) {
                    if (!isset($replace[$placeholder]) || $replace[$placeholder] !== '') {
                        $removed[$index] = false;
                        break;
                    }
                }
            }
        }
        $count = count($lines);
        foreach ($lines as $index => $line) {
            if (isset($removed[$index]) || substr(rtrim($line), -1) !== ':') {
                continue;
            }
            $hasRemovedLine = false;
            for ($next = $index + 1; $next < $count && trim($lines[$next]) !== ''; $next++) {
                if (empty($removed[$next])) {
                    continue 2;
                }
                $hasRemovedLine = true;
            }
            $removed[$index] = $hasRemovedLine;
        }
        // Skip an empty line that follows an empty line when lines between
        // them were removed.
        $result = [];
        $hasRemoved = false;
        foreach ($lines as $index => $line) {
            if (!empty($removed[$index])) {
                $hasRemoved = true;
                continue;
            }
            if ($hasRemoved && trim($line) === '' && $result && trim(end($result)) === '') {
                continue;
            }
            $hasRemoved = false;
            $result[] = $line;
        }
        return implode("\n", $result);
    }

    /**
     * Extract property term placeholders (prefix:localName) from the message
     * and return their values from the resource.
     */
    protected function getResourcePropertyPlaceholders(string $message, $resource): array
    {
        $placeholders = [];

        // Find all placeholders that look like property terms
        // (prefix:localName): exactly one colon, alphanumeric/underscore chars.
        $matches = [];
        if (!preg_match_all('/\{([a-zA-Z][a-zA-Z0-9]*:[a-zA-Z][a-zA-Z0-9_]*)\}/', $message, $matches)) {
            return $placeholders;
        }

        $terms = array_unique($matches[1]);
        foreach ($terms as $term) {
            $value = $resource->value($term);
            // Use the first value if available.
            $placeholders[$term] = $value ? (string) $value : '';
        }

        return $placeholders;
    }

    /**
     * Build the multi-resource placeholders for a list of resource ids.
     *
     * Uses the resource own controller name (item, item-set, media, and module
     * ones like digital-object), so no entity/controller map is needed.
     *
     * @param int[] $ids
     * @param \Omeka\Api\Representation\SiteRepresentation $site
     * @param string[] $resourceTerms Property terms found in the message, for
     *   the {resources::term} placeholders (slower, filled only when present).
     */
    protected function getResourcesPlaceholders(array $ids, $site, array $resourceTerms = []): array
    {
        $placeholders = [];
        if (!$ids || !$site) {
            return $placeholders;
        }

        /** @var \Omeka\Api\Representation\AbstractResourceEntityRepresentation[] $resources */
        $resources = $this->api->search('resources', ['id' => $ids])->getContent();
        if (!$resources) {
            return $placeholders;
        }

        $urls = [];
        $titles = [];
        $byController = [];
        foreach ($resources as $resource) {
            $rid = $resource->id();
            $controller = $resource->getControllerName();
            $titles[$rid] = $resource->displayTitle();
            $byController[$controller][] = $rid;
            $urls[$rid] = $this->urlFromRoute(
                'site/resource-id',
                ['site-slug' => $site->slug(), 'controller' => $controller, 'id' => $rid],
                ['force_canonical' => true]
            );
        }

        // {resources}, {resources_urls} (alias) and {resources_ids}.
        $placeholders['resources'] = implode(', ', $urls);
        $placeholders['resources_urls'] = implode(', ', $urls);
        $placeholders['resources_ids'] = implode(', ', array_keys($urls));

        // {resources_url} and {resources_url_admin}: one browse url per type.
        $publicBrowse = [];
        $adminBrowse = [];
        foreach ($byController as $controller => $cids) {
            $publicBrowse[] = $this->urlFromRoute(
                'site/resource',
                ['site-slug' => $site->slug(), 'controller' => $controller],
                ['query' => ['id' => implode(',', $cids)], 'force_canonical' => true]
            );
            $adminBrowse[] = $this->urlFromRoute(
                'admin/default',
                ['controller' => $controller],
                ['query' => ['id' => implode(',', $cids)], 'force_canonical' => true]
            );
        }
        $placeholders['resources_url'] = implode(' ', $publicBrowse);
        $placeholders['resources_url_admin'] = implode(' ', $adminBrowse);

        // {resources::property term}: list of values per term.
        foreach ($resourceTerms as $term) {
            $termVals = [];
            foreach ($resources as $resource) {
                $value = $resource->value($term);
                if ($value) {
                    $termVals[] = (string) $value;
                }
            }
            $placeholders['resources::' . $term] = implode(', ', $termVals);
        }

        // {resources_links}: html list of links.
        $placeholders['resources_links'] = implode(', ', array_map(
            fn ($rid) => sprintf(
                '<a href="%s">%s</a>',
                htmlspecialchars((string) $urls[$rid], ENT_QUOTES | ENT_SUBSTITUTE),
                htmlspecialchars((string) $titles[$rid], ENT_QUOTES | ENT_SUBSTITUTE)
            ),
            array_keys($urls)
        ));

        return $placeholders;
    }

    public function getDefaultSubject(
        string $settingKey,
        string $defaultMessage,
        array $placeholders = [],
        array $context = []
    ): string {
        $subject = $this->settings->get($settingKey);
        if (empty($subject)) {
            $subject = $defaultMessage;
        }
        return $this->fillMessage($subject, $placeholders, $context);
    }

    public function processMyselfOptions(
        array $myselfOptions,
        $user,
        array &$cc,
        array &$bcc,
        array &$replyTo
    ): void {
        if (!$user) {
            return;
        }

        $userEmail = $user->getEmail();
        $userName = $user->getName();

        if (in_array('cc', $myselfOptions)) {
            $cc[$userEmail] = $userName;
        }
        if (in_array('bcc', $myselfOptions)) {
            $bcc[$userEmail] = $userName;
        }
        if (in_array('reply', $myselfOptions)) {
            $replyTo[$userEmail] = $userName;
        }
    }
}
