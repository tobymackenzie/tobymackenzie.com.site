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
		$projectPath = realpath(self::PATH);
		$autoloadPath = $projectPath . '/vendor/autoload.php';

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
	}
	static public function postComposer(){
		$projectPath = realpath(self::PATH);

		//--make sure we have dist and var folders, needed for composer post scripts
		foreach([
			'dist',
			'dist/public',
			'var',
			'var/cache',
			'var/logs',
		] as $dir){
			$path = $projectPath . '/' . $dir;
			if(!file_exists($path)){
				echo "making directory: {$path}\n";
				passthru('mkdir ' . $path);
			}
		}

		//--make sure we have data folder
		$dataPath = $projectPath . '/data';
		if(!file_exists($dataPath)){
			echo "cloning site data\n";
			passthru("git clone https://github.com/tobymackenzie/tobymackenzie.com.data.git {$dataPath}");
		}

		//--clear cache
		echo "clearing cache\n";
		exec("bin/public cache:clear --env prod");
		exec("bin/public cache:clear");

		//--install bundle assets
		echo "installing bundle assets\n";
		exec("bin/public assets:install --symlink --relative dist/public");
	}

	//==boot
	static public function getApp(): App{
		if(empty(self::$app)){
			//--build app
			self::$app = App::create([
				'bundles'=> [
					'@standard',
					'TJM\WikiBlog\TJMWikiBlogBundle',
					'TJM\WikiSiteBundle\TJMWikiSiteBundle',
				],
				'env'=> (getenv('TMWEB_DEV') ? 'dev' : null),
				'paths'=> [
					'project'=> self::PATH,
				],
				'timezone'=> 'America/New_York',
			]);
		}
		return self::$app;
	}

	//==profiling
	static protected int $time;
	static public function time($message){
		$time = time() - static::$time;
		echo "$message ({$time})\n";
	}
	static public function timeStart(){
		static::$time = time();
	}
}
