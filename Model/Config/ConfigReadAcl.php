<?php
/**
 * @author    Magebit <info@magebit.com>
 * @copyright Copyright (c) Magebit, Ltd. (https://magebit.com)
 * @license   MIT
 */
declare(strict_types=1);

namespace Magebit\Mcp\Model\Config;

use Magento\Config\Model\Config\Structure;
use Magento\Config\Model\Config\Structure\Element\Section;

/**
 * The admin resources a role needs to see a stored configuration value in Stores > Configuration.
 *
 * A value is shown by the field that stores it, in the section that declares that field, and the section's
 * `<resource>` decides who may open it. A stored path can be written by more than one field (`<config_path>`),
 * so every declaring section's resource is required. A path no field stores, or one declared in a section
 * without a resource, has no admin-panel equivalent: {@see self::resourcesFor()} answers null and the caller
 * refuses the read.
 */
class ConfigReadAcl
{
    /**
     * @param Structure $configStructure The adminhtml structure; the plain one is empty on the frontend.
     */
    public function __construct(
        private readonly Structure $configStructure
    ) {
    }

    /**
     * @param string $path Stored configuration path, as in `core_config_data.path`.
     * @return array<int, string>|null Resources that must all be allowed, or null when the read is refused.
     */
    public function resourcesFor(string $path): ?array
    {
        $fieldPaths = $this->configStructure->getFieldPaths();
        $declaring = $fieldPaths[$path] ?? [];
        if (!is_array($declaring) || $declaring === []) {
            return null;
        }

        $resources = [];
        foreach ($declaring as $structurePath) {
            // A non-string entry gives no section, and so no resource: the read is refused below.
            $sectionId = explode('/', is_string($structurePath) ? $structurePath : '')[0];
            $section = $sectionId === '' ? null : $this->configStructure->getElement($sectionId);
            $resource = $section instanceof Section ? $section->getAttribute('resource') : null;
            if (!is_string($resource) || $resource === '') {
                return null;
            }
            $resources[$resource] = true;
        }

        $list = array_keys($resources);
        sort($list);
        return $list;
    }
}
