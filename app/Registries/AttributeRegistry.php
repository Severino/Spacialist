<?php

namespace App\Registries;

use App\AttributeTypes\AttributeBase;
use App\Plugin;
use App\Services\Plugin\AttributeService;
use Illuminate\Support\Arr;

class AttributeRegistry {
    private static array $types = [];
    private static bool $loaded = false;

    private static function reset(): void {
        self::$types = [];
        self::$loaded = false;
    }

    /**
     * Forgets the registered types, so they are rebuilt on the next access.
     * Must be called whenever the available attribute types change,
     * e.g. when a plugin's attributes are installed or uninstalled.
     */
    public static function flush(): void {
        self::reset();
    }

    /**
     * Builds the registry once per process. Before, every lookup globbed
     * the core attribute classes and queried the plugin attributes again.
     */
    private static function load(): void {
        if(self::$loaded) {
            return;
        }

        try {
            self::registerCoreTypes();
            self::registerPluginTypes();
        } catch(\Throwable $e) {
            self::reset();
            throw $e;
        }
        self::$loaded = true;
    }

    private static function register(AttributeBase $type, ?string $pluginName = null): void {
        $key = $type::getType();
        if(array_key_exists($key, self::$types)) {
            throw new \Exception("Attribute type '{$key}' is already registered.");
        }
        self::$types[$key] = [
            'class' => $type::class,
        ];
        if(isset($pluginName)) {
            self::$types[$key]['plugin'] = $pluginName;
        }
    }

    private static function registerCoreTypes(): void {
        $files = glob(base_path('/app/AttributeTypes') . '/*.php');
        foreach($files as $file) {
            $className = basename($file, '.php');
            $class = "App\\AttributeTypes\\{$className}";

            // Skip all abstract classes
            if((new \ReflectionClass($class))->isAbstract()) {
                continue;
            }

            self::register(new $class());
        }
    }

    private static function registerPluginTypes(): void {
        $pluginAttributeTypes = app(AttributeService::class)->getData();
        foreach($pluginAttributeTypes as $attributeType) {
            $pluginName = $attributeType["plugin_name"];
            $AttributeNamespace = $attributeType['src'];

            if(!class_exists($AttributeNamespace)) {
                info("Attribute class '{$AttributeNamespace}' does not exist.");
                continue;
            }

            if(!is_subclass_of($AttributeNamespace, AttributeBase::class)) {
                info("Attribute class '{$AttributeNamespace}' is not a subclass of AttributeBase.");
                continue;
            }

            self::register(new $AttributeNamespace(), $pluginName);
        }
    }

    public static function getTypes(bool $serialized = false, array $filters = []): array {
        self::load();

        if(count($filters) > 0) {
            $types = Arr::where(self::$types, function(array $typeDef, string $key) use ($filters) {
                $attr = $typeDef['class'];
                foreach($filters as $on => $value) {
                    if($on == "datatype") {
                        if($attr::getType() != $value) return false;
                    } else if($on == "in_table") {
                        if($attr::getInTable() != $value) return false;
                    } else if($on == "field") {
                        if($attr::getField() != $value) return false;
                    } else if($on == "has_selection") {
                        if($attr::getHasSelection() != $value) return false;
                    }
                }
                return true;
            });
        } else {
            $types = self::$types;
        }

        if($serialized) {
            return array_values(array_map(function(array $typeDef) {
                $data = $typeDef['class']::serialized();
                if(array_key_exists('plugin', $typeDef) && isset($typeDef['plugin'])) {
                    $data['plugin'] = $typeDef['plugin'];
                    $data['label'] = $typeDef['class']::getLabel();
                }
                return $data;
            }, $types));
        } else {
            return $types;
        }
    }

    public static function getMatchingClass(string $datatype): bool|AttributeBase {
        $types = AttributeRegistry::getTypes();
        if(array_key_exists($datatype, $types)) {
            return new $types[$datatype]['class']();
        }

        return false;
    }
}