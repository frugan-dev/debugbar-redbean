# DebugBar RedBean Collector

RedBean ORM collector for [PHP DebugBar](https://github.com/maximebf/php-debugbar).

## Installation

```bash
composer require frugan-dev/debugbar-redbean
```

## Usage

```php
use Frugan\DebugbarRedbean\RedBeanCollector;

// Add to DebugBar
$debugbar = new DebugBar\StandardDebugBar();
$debugbar->addCollector(new RedBeanCollector());
```

### With custom logger

```php
use RedBeanPHP\Facade as R;

$logger = R::getLogger();
$debugbar->addCollector(new RedBeanCollector($logger));
```

## Related

- [filisko/debugbar-redbean](https://github.com/filisko/debugbar-redbean)

## License

MIT