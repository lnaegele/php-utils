<?PHP
declare(strict_types=1);
namespace Jolutions\PhpUtils\Appsettings;

use Exception;

class AppsettingsManager
{
	private static $appsettings = null;

    public function __construct(
        private string $directory,
    ) {}
	
	public function has($name): bool {
		$this->checkLoaded();
        return array_key_exists($name, self::$appsettings);
	}
	
	public function get($name): mixed {
		$this->checkLoaded();
        if (!array_key_exists($name, self::$appsettings)) {
			throw new Exception("Appsettings file does not contain key '".$name."'.");
		}
		return self::$appsettings[$name];
	}

	/**
	 * @template T of object
	 * @param class-string<T> $className
	 */
	public function hasConfiguration($className): bool {
        $clazz = new \ReflectionClass($className);
		return $this->has($clazz->getShortName());
	}

	/**
	 * Creates the configuration object from the appsettings entry named like the class (short name).
	 * Only the class's declared public properties are set, other keys of the entry are ignored. So an application
	 * can read the same entry with its own class for additional settings (e.g. two classes "OidcConfiguration").
	 * @template T of object
	 * @param class-string<T> $className
	 * @return T
	 */
	public function getConfiguration($className): object {
        $clazz = new \ReflectionClass($className);

        // Check constructor has no properties
        $cParams = $clazz->getConstructor()?->getParameters();
        if ($cParams != null && count($cParams)>0) {
            throw new \Exception('Class ' . $className . ' can not be instantiated as it does not provide a parameterless constructor.');
        }

        $result = $clazz->newInstanceArgs();

		$data = $this->get($clazz->getShortName());
		foreach ($data as $key => $value) {
			// keys without a declared property would create dynamic properties (deprecated since PHP 8.2)
			if (!$clazz->hasProperty($key)) continue;
			$property = $clazz->getProperty($key);
			if (!$property->isPublic() || $property->isStatic()) continue;
			$result->{$key} = $value;
		}
		return $result;
	}

	public function getAppSettingsDirectory(): string {
		return $this->directory;
	}
	
	private function checkLoaded() {
        $serverName = $_SERVER['SERVER_NAME'];
        $fileName = "appsettings.$serverName.json";
        if (!file_exists("$this->directory/$fileName")) {
            $fileName = "appsettings.json";
        }

        $filePath = "$this->directory/$fileName";
		if (!file_exists($filePath)) throw new Exception("Appsettings file '".$filePath."' does not exist.");
		$content = json_decode(file_get_contents($filePath), true);
		if ($content==null) throw new Exception("Malformed appsettings file '".$filePath."'.");
		self::$appsettings = $content;
	}
}