<?php
namespace PublicApp;
use TJM\Files\Files;
use TJM\SyWeb\App;

class TMSite{
	const PATH = __DIR__ . '/..';
	static protected $isBuild = false;
	static protected App $app;

	//==build
	//-# settings that need to be accessed in multiple places for dev but also accessed in prod without loading dev classes
	static public function isBuilding(){
		return static::$isBuild;
	}
	static public function setIsBuild(bool $val){
		static::$isBuild = $val;
	}

	//==init
	static public function init(){
		//--config
		$projectPath = realpath(__DIR__ . '/..');
		$autoloadPath = $projectPath . '/vendor/autoload.php';

		//--make sure we have var folders
		foreach([
			'var',
			'var/cache',
			'var/logs',
		] as $dir){
			$path = $projectPath . '/' . $dir;
			if(!file_exists($path)){
				echo "making var directory: {$path}\n";
				passthru('mkdir ' . $path);
			}
		}

		//--make sure we have vendors installed
		if(!file_exists($autoloadPath)){
			chdir($projectPath);
			$composerCommand = $localCompser = __DIR__ . '/composer';
			if(!file_exists($localCompser)){
				if(empty(shell_exec("which composer"))){
					throw new Exception("Composer must be installed to install project dependencies");
				}else{
					$composerCommand = 'composer';
				}
			}
			echo "installing dependencies\n";
			passthru($composerCommand . ' install', $return);
			if($return !== 0){
				throw new Exception("Installing project dependencies failed");
			}
		}

		$dataPath = $projectPath . '/data';
		//--make sure we have data folder
		if(!file_exists($dataPath)){
			echo "cloning site data\n";
			passthru("git clone https://github.com/tobymackenzie/tobymackenzie.com.data.git {$dataPath}");
		}
	}

	//==boot
	static public function getApp(): App{
		if(empty(self::$app)){
			//--set our timezone for this request only, unsure if ini would cause problems elsewhere
			date_default_timezone_set('America/New_York');
			//--build app
			$app = new App([
				'bundles'=> [
					'Symfony\Bundle\FrameworkBundle\FrameworkBundle',
					'Symfony\Bundle\TwigBundle\TwigBundle',
					'Symfony\Bundle\MonologBundle\MonologBundle',
					'TJM\SySite\TJMSySiteBundle',
					'TJM\WikiBlog\TJMWikiBlogBundle',
					'TJM\WikiSiteBundle\TJMWikiSiteBundle',
					'Symfony\Bundle\DebugBundle\DebugBundle'=> ['dev', 'test'],
					'Symfony\Bundle\WebProfilerBundle\WebProfilerBundle'=> ['dev', 'test'],
				],
				'paths'=> [
					'app'=> self::PATH,
					'project'=> self::PATH,
				],
			]);
			if(defined('PHPUNIT_COMPOSER_INSTALL')){
				//-# must be declared global for PHPUnit > 9
				$GLOBALS['app'] = $app;
			}
			if(getenv('TMWEB_DEV')){
				$app->setEnvironment('dev');
			}
			self::$app = $app;
		}
		return self::$app;
	}
}
