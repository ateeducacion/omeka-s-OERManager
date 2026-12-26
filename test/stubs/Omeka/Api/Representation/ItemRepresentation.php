<?php

namespace Omeka\Api\Representation;

class ItemRepresentation extends AbstractResourceEntityRepresentation
{
    public function thumbnailDisplayUrls()
    {
        return [];
    }

    public function itemSets()
    {
        return [];
    }

    /** @return array<int, mixed> site id => site representation, as the core returns it */
    public function sites()
    {
        return [];
    }

    public function url()
    {
        return "";
    }

    public function primaryMedia()
    {
        return null;
    }

    public function siteUrl($siteSlug = null, $canonical = false)
    {
        return ($canonical ? 'https://example.org' : '') . "/s/$siteSlug/item";
    }
}
