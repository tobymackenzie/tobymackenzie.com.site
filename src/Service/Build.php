<?php
namespace PublicApp\Service;
use Exception;
use DOMDocument;
use PublicApp\TMSite;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Process\Process;
use Symfony\Component\Routing\RouterInterface;
use TJM\Files\Files;
use TJM\StaticWebTasks\Task as StaticWebTask;
use TJM\StaticWebTasks\SinglePathTask;
use TJM\WebCrawler\Crawler;
use TJM\WebCrawler\Response;
use TJM\Wiki\Wiki;
use TJM\WikiSite\WikiSite;
use TJM\Data\AutoAccessorTrait;

class Build{
	use AutoAccessorTrait;

	protected $assetLinks = [];
	protected string $buildPath = 'dist';
	protected string $canonicalHost;
	protected $assetsRoot = '/_assets';
	protected array $fonts = [];
	protected string $fontsDest = 'fonts';
	protected $projectPath;
	protected ?RouterInterface $router = null;
	protected $scriptsPath = 'scripts';
	protected $scriptsDest = 'scripts';
	protected array $staticFormats = ['md', 'txt', 'xhtml'];
	protected $stylesPath = 'styles';
	protected $stylesDest = 'styles';
	protected $svgDefaults = [];
	protected $svgSets = [];
	protected $svgs = [];
	protected $svgsDest = 'svgs';
	protected ?WikiSite $wikiSite = null;

	public function linkAssets($dist = 'public'){
		if($this->assetLinks){
			$this->createAssetsDir($dist);
			if($dist === 'dev'){
				foreach($this->assetLinks as $link){
					Files::symlinkRelativelySafely($this->getAssetsDest($dist) . '/' . $link['dest'], $this->getAssetsDest('public') . '/' . $link['dest']);
				}
			}else{
				foreach($this->assetLinks as $link){
					if(is_string($link)){
						$link = ['dest'=> $link, 'src'=> $link];
					}
					if(!(isset($link['dest']) && $link['src'])){
						throw new Exception('Assets link is malformed: ' . json_encode($link));
					}
					if(substr($link['src'], 0, 1) === '/'){
						$from = $link['src'];
					}else{
						$from = $this->projectPath . '/' . $link['src'];
					}
					if(substr($link['dest'], 0, 1) === '/'){
						$at = $link['dest'];
					}else{
						$at = $this->getAssetsDest() . '/' . $link['dest'];
					}
					if(strpos($from, '*') !== false){
						if(!file_exists($at)){
							exec("mkdir -p {$at}");
						}
						$froms = glob($from);
					}else{
						$froms = [$from];
					}
					foreach($froms as $from){
						Files::symlinkRelativelySafely($at, $from);
					}
				}

				//-!! "building" media via symlink, but this isn't a good place to put this.  How was this working before now?
				if(empty($this->wikiSite)){
					$this->wikiSite = TMSite::getApp()->getKernel()->getContainer()->get(WikiSite::class);
				}
				Files::symlinkRelativelySafely($this->getDistPath() . '/blog/media', $this->wikiSite->getWiki()->getPath() . '/blog/media');
			}
		}
	}
	public function createAssetsDir($dist = 'public'){
		if($this->getAssetsDest($dist) && !file_exists($this->getAssetsDest($dist))){
			return exec("mkdir -p {$this->getAssetsDest($dist)}");
		}
		return false;
	}
	public function clearBuildDir($dist = 'public'){
		$dest = $this->getDistPath($dist);
		if($dest && is_dir($dest)){
			return passthru("find -P {$dest} -mindepth 1 -delete");
		}
		$cache = $this->getDistCachePath($dist);
		if(file_exists($cache)){
			passthru("rm -r " . escapeshellarg($cache));
		}
		return false;
	}
	public function installDependencies(bool $force = false, ?OutputInterface $output = null){
		if($force || !is_dir($this->projectPath . '/node_modules')){
			if($output){
				$output->writeln('Installing build dependencies');
			}
			$binOpts = ['yarn', 'yarnpkg', 'pnpm', 'npm'];
			foreach($binOpts as $tryBin){
				if(shell_exec('which ' . $tryBin)){
					$bin = $tryBin;
					break;
				}
			}
			if(!isset($bin)){
				if($output){
					$output->error('Installing dependencies requires yarn or similar known package manager');
				}
				return false;
			}
			$startPath = realpath(getcwd());
			$inPath = realpath($this->projectPath);
			$cd = false;
			if($startPath !== $inPath){
				chdir($inPath);
				$cd = true;
			}
			exec($bin . ' install');
			if($cd){
				chdir($startPath);
			}
		}elseif($output){
			$output->writeln('Dependencies already installed.  Update with -f');
		}
	}
	protected function buildFont(string $src, string $dist = 'public', bool $force = false){
		$distPath = $this->getFontsDistPath($dist);
		if(!file_exists($distPath)){
			exec("mkdir -p {$distPath}");
		}
		$dest = $this->getFontsDistPath($dist) . '/' . pathinfo($src, PATHINFO_FILENAME) . '.woff2';
		if($force || !file_exists($dest)){
			exec("fontforge -lang=ff -c 'Open(\$1); Generate(\$2);' {$src} {$dest}\n");
		}
		return $dest;
	}
	public function buildFonts($dist = 'public', $force = false, ?OutputInterface $output = null){
		if($this->fonts){
			$built = [];
			foreach($this->fonts as $font){
				$fullPath = substr($font, 0, 1) === '/' ? $font : $this->projectPath . '/' . $font;
				if(is_dir($fullPath)){
					foreach(glob($fullPath . '/*.*') as $sFont){
						$built[] = $this->buildFont($sFont, $dist, $force);
					}
				}elseif(file_exists($fullPath)){
					$built[] = $this->buildFont($fullPath, $dist, $force);
				}elseif($output){
					$output->writeln("Font {$font} not found at path {$path}.");
				}
			}
			//-! remove fonts not in the built array
		}
	}
	public function buildSvgs($dist = 'public', $force = false){
		if($this->svgs){
			$distPath = $this->getSvgDistPath($dist);
			if($dist === 'dev'){
				Files::symlinkRelativelySafely($distPath, $this->getSvgDistPath('public'));
			}else{
				if(!file_exists($distPath)){
					exec("mkdir -p {$distPath}");
				}
				foreach($this->svgs as $svg){
					$attr = [];
					if(is_string($svg)){
						$dest = basename($svg);
						$src = $svg;
						$set = null;
					}else{
						$src = $svg['src'] ?? null;
						$dest = $svg['dest'] ?? basename($src);
						$set = $svg['set'] ?? null;
						if(isset($svg['attr'])){
							$attr = $svg['attr'];
						}
					}
					if($set && isset($this->svgSets[$set])){
						$set = $this->svgSets[$set];
						if(is_string($set)){
							$set = ['src'=> $set];
						}
						if(isset($set['attr'])){
							$attr = array_merge($set['attr'], $attr);
						}
						if(isset($set['src']) && substr($src, 0, 1) !== '/'){
							if(substr($set['src'], 0, 1) !== '/'){
								$set['src'] = $this->projectPath . '/' . $set['src'];
							}
							$src = $set['src'] . '/' . $src;
						}
					}
					if(isset($this->svgDefaults['attr'])){
						$attr = array_merge($this->svgDefaults['attr'], $attr);
					}
					if($src && $dest){
						if(substr($dest, 0, 1) !== '/'){
							$dest = $distPath . '/' . $dest;
						}
						if(!$force && !$this->doesFileNeedBuilt($dest, $src)){
							continue;
						}
						if(pathinfo($dest, PATHINFO_EXTENSION) === 'svg' && $attr){
							$svg = new DOMDocument();
							$svg->load($src);
							$root = $svg->documentElement;
							foreach($attr as $key=> $value){
								$root->setAttribute($key, $value);
							}
							file_put_contents($dest, $svg->saveXML());
						}else{
							copy($src, $dest);
						}
					}
				}
			}
		}
	}
	public function installWebRootFiles($dist = 'public'){
		foreach(glob(__DIR__ . '/../www/{.??*,.[!.],*}', GLOB_BRACE) as $from){
			$to = $this->getDistPath($dist) . '/' . basename($from);
			Files::symlinkRelativelySafely($to, $from, $this->projectPath);
		}
	}

	/*=====
	==css
	=====*/
	public function buildCSS($dist = 'public', $force = false, ?OutputInterface $output = null){
		if(shell_exec('which sassc')){
			$sassBin = 'sassc';
		}elseif(shell_exec('which sass')){
			$sassBin = 'sass';
		}else{
			throw new Exception("No sass command found on shell path.");
		}
		if($dist === 'public'){
			$sassBin .= ' --style compressed';
		}else{
			$sassBin .= " --line-numbers";
		}
		if(shell_exec('which postcss')){
			$postCSSBin = "postcss --config . --no-map";
		}else{
			$postCSSBin = null;
		}
		$basePath = __DIR__ . '/..';
		chdir($basePath);
		$processes = [];
		$dest = $this->getStylesDistPath($dist);
		if(!file_exists($dest)){
			exec("mkdir -p {$dest}");
		}
		$stylesPath = $this->getStylesPath();
		$stylesLength = strlen($stylesPath);
		foreach(array_merge(
			glob("{$stylesPath}/*.scss"),
			glob("{$stylesPath}/*/main.scss")
		)as $file){
			$subPath = substr($file, $stylesLength + 1);
			$fileBase = basename($file, '.scss');
			if($fileBase[0] === '_'){
				continue;
			}
			$isDir = strpos($subPath, '/') !== false;
			$name = $isDir ? explode('/', $subPath)[0] : $fileBase;
			$fileDest = "{$dest}/{$name}.css";

			//--check if need built, skip if not
			//-# need to check whole src styles dir, no easy way to check only files that would be in this build
			if(!$force){
				if($isDir){
					$needsBuilt = $this->doesFileNeedBuilt($fileDest, $this->getStylesPath() . '/' . $name, ['srcFind'=> '-name "*.scss"']);
				}else{
					$needsBuilt = $this->doesFileNeedBuilt($fileDest, $file);
				}
				if(!$needsBuilt){
					if($output && $output->getVerbosity() >= OutputInterface::VERBOSITY_VERBOSE){
						$output->writeln("Skipping '{$name}' build source, doesn't need built");
					}
					continue;
				}
			}

			$run = "{$sassBin} {$file}";
			if($postCSSBin){
				$run .= ' | ' . $postCSSBin;
			}
			$run .= " > {$fileDest}";
			if($output && $output->getVerbosity() >= OutputInterface::VERBOSITY_VERBOSE){
				$run = $this->modifyCommandToOutputSizes($run, $fileDest, $name);
			}
			$process = Process::fromShellCommandline($run, $basePath);
			$process->start();
			$processes[] = $process;
		}
		if(empty($processes)){
			if($output && $output->getVerbosity() >= OutputInterface::VERBOSITY_VERBOSE){
				$output->writeln("No styles need built");
			}
			return false;
		}
		foreach($processes as $process){
			$process->wait();
			if(!$process->isSuccessful()){
				if($output){
					$output->writeln('<error>CSS build failure</error>');
				}else{
					throw new Exception("CSS build failure");
				}
			}
			if($output) $output->write($process->getErrorOutput() . $process->getOutput());
		}
	}

	/*=====
	==js
	=====*/
	public function buildJS($compiler = 'rollup', $dist = 'dev', $force = false, ?OutputInterface $output = null){
		$src = $this->getScriptsPath();
		$dest = $this->getScriptsDistPath($dist);
		if($dist === 'dev'){
			Files::symlinkRelativelySafely($dest, $src);
			if($output) $output->writeln("symlink $dest, $src");
		}else{
			if(!file_exists($dest)){
				exec("mkdir -p {$dest}");
			}
			if($compiler === 'uglify'){
				$files = $this->recursiveGlob($src . '/*.js');
			}else{
				$files = glob($src . '/*.js');
			}
			foreach($files as $file){
				$baseName = str_replace($src . '/', '', $file);
				if($baseName !== 'proxy-worker.js' || $compiler === 'webpack'){ //-!! uglify can't seem to process es6
					$destPath = "{$dest}/{$baseName}";
					//-! using whole src dir date since we can't easily determine which files are imported
					if(!$force && file_exists($destPath) && file_exists($file) && !$this->doesFileNeedBuilt($destPath, $src, ['srcFind'=> '-name "*.js"'])){
						continue;
					}
					switch($compiler){
						//-# rollup builds about 500 bytes smaller than webpack currently, so it's default.
						case 'rollup':
						default:
							$command = "rollup {$file} --output.format iife --plugin " . escapeshellarg('./node_modules/@rollup/plugin-strip={labels: ["dev"]}') . " | uglifyjs --compress --mangle > {$destPath}";
						break;
						case 'uglify':
							$command = str_replace("\n", '', "uglifyjs
								--compress
								--mangle
								-o {$destPath}
								-- {$file}"
							);
						break;
						case 'webpack':
							$command = "webpack {$file} --output {$destPath} --mode production";
						break;
					}
					if($output && $output->getVerbosity() >= OutputInterface::VERBOSITY_VERBOSE){
						$command = $this->modifyCommandToOutputSizes($command, $destPath, $baseName);
					}
					passthru($command);
				}
			}

			//--loaded lib
			foreach([
				"{$src}/lib/prismjs"=> "{$dest}/prismjs",
			] as $to=> $from){
				Files::symlinkRelativelySafely($from, $to);
				if($output) $output->writeln($from . ' ' . $to);
			}
		}
	}

	/*=====
	==pages
	=====*/
	public function buildStaticPages($dist = 'public', ?array $newPaths = null, $force = false, ?OutputInterface $output = null){
		$app = TMSite::getApp();
		//--no static for dev site
		if($dist === 'dev'){
			return false;
		}
		TMSite::setIsBuild(true);
		$this->router->getContext()->setHost($this->canonicalHost);

		//--need clean output in task, so use separate kernel, done here so we can get same Wiki for sharing cache
		if($app->getEnvironment() !== 'prod'){
			$origEnv = $app->getEnvironment();
			$origKernel = $app->getKernel();
			$app->setEnvironment('prod');
			$app->setKernel($app->createKernel());
			$kernel = $app->getKernel();
			$kernel->boot();
			$this->wikiSite = $kernel->getContainer()->get(WikiSite::class);
		}

		//--check for changed files since last build via cache, unless forcing
		$buildMethod = 'full';
		if(
			$newPaths
			|| (!$force && file_exists($this->getStaticCacheLastPath($dist)))
		){
			$paths = [];
			$wikiPath = $this->wikiSite->getWiki()->getPath();
			if(empty($newPaths)){
				//-!! media ignored because it is symlinked in assets, but that will likely change at some point
				$newPaths = shell_exec('find ' . escapeshellarg($wikiPath) . ' -not -path "*/blog/drafts/*" -not -path "*/blog/media/*" -not -path "*/examples/*"  -not -path "*/ideas/drafts/*" -type f -not -name ".*" -newer ' . escapeshellarg($this->getStaticCacheLastPath($dist)));
				if($newPaths && trim($newPaths)){
					$newPaths = explode("\n", trim($newPaths));
					//--only build this if less than limit
					if(count($newPaths) > 10){
						$newPaths = null;
					}
				}
				if(empty($newPaths)){
					$buildMethod = 'none';
					$output && $output->writeln("Nothing to build");
				}
			}
			if($newPaths){
				//--we want to do something with the paths
				$buildMethod = 'single';
				$crawler = $this->getStaticPageCrawler();
				foreach($newPaths as $path){
					if(strpos($path, $wikiPath) !== false){
						$path = substr($path, strlen($wikiPath));
					}
					$ext = pathinfo($path, PATHINFO_EXTENSION);
					if($ext && $ext === 'md'){
						if(strpos($path, '/') === false || strrpos($path, '/') !== 0){
							$path = pathinfo($path, PATHINFO_DIRNAME) . '/' . pathinfo($path, PATHINFO_FILENAME);
						}else{
							$path = '/' . pathinfo($path, PATHINFO_FILENAME);
						}
					}
					$buildPath = function($path) use($crawler, $dist, &$paths){
						$paths[] = $path;
						$task = new SinglePathTask($crawler, $this->getDistPath($dist), $path);
						echo "building path $path\n";
						$task->do();
					};
					$buildPage = function($path) use($buildPath, $ext){
						$buildPath($path);
						if($ext === 'md'){
							foreach($this->staticFormats as $format){
								$buildPath($path . '.' . $format);
							}
						}
					};
					$buildPage($path);
					if($ext === 'md' && substr($path, 0, 5) === '/blog'){
						$fn = pathinfo($path, PATHINFO_FILENAME);
						if($fn === 'mentions'){
							//--for mentions, only need to build connected post
							$buildPage(pathinfo($path, PATHINFO_DIRNAME));
						}else{
							//--for posts, we must build all parent "dirs"
							$otherPath = pathinfo($path, PATHINFO_DIRNAME);
							while(strlen($otherPath) > 1){
								$buildPage($otherPath);
								$otherPath = pathinfo($otherPath, PATHINFO_DIRNAME);
							}
							//--must build rss feed
							$buildPage('/blog/feed.xml');
						}
					}
				}
			}
		}

		if($buildMethod === 'full'){
		//--build path array
		$exclude = [
			'/.htaccess',
			'/_/*',
			'/_assets/*',
			'/_assets-dev/*',
			'/_maintenance.html',
			'/examples',
			'/favicon.ico',
			'/icon-*',
			'/index*.php',
			'/sites',
		];
		//---get wiki page paths
		//-! drafts should probably be blocked upstream
		$findOpts = '-not -path "*/mentions/*" -not -path "*/drafts/*" -not -path "*/examples/*"';
		$paths = $this->wikiSite->getPagePaths(null, $findOpts);
		//-! add blog tags, years, months, days, blog home, feed, media (maybe symlink?)
		//---add multi-format other paths
		$paths[] = $this->router->generate('public_robots');
		$paths[] = $this->router->generate('public_site_nav');
		$paths[] = $this->router->generate('public_page', ['id'=> 'blog']);
		foreach($this->wikiSite->getWiki()->listDir('/blog', Wiki::LIST_WIKIPATH) as $path){
			if(is_numeric(pathinfo($path, PATHINFO_FILENAME))){
				$paths[] = $this->router->generate('public_page', ['id'=> substr($path, 1)]);
				//-! takes too long to build currently
				// foreach($this->wikiSite->getWiki()->listDir($path, Wiki::LIST_WIKIPATH) as $mPath){
					// $paths[] = $this->router->generate('public_page', ['id'=> substr($mPath, 1)]);
					// foreach($this->wikiSite->getWiki()->listDir($mPath, Wiki::LIST_WIKIPATH) as $dPath){
						// $paths[] = $this->router->generate('public_page', ['id'=> substr($dPath, 1)]);
					// }
				// }
			}
		}
		//-! takes too long to build currently
		// foreach(explode("\n", $this->wikiSite->getWiki()->getFile('/blog/tag.csv')->getContent()) as $key=> $tagLine){
			// if($key === 0 || empty($tagLine)){
				// continue;
			// }
			// $tag = explode(',', $tagLine)[0];
			// $paths[] = $this->router->generate('public_page', ['id'=> 'blog/tag/' . $tag]);
		// }
		foreach($paths as $key=> $path){
			if(!pathinfo($path, PATHINFO_EXTENSION)){
				if($path === '/'){
					$path = '/index';
				}
				foreach($this->staticFormats as $format){
					$paths[] = $path . '.' . $format;
				}
			}
		}

		//--remove files not modified since last build
		//-! must force if template changes are made
		if(!$force){
			$wiki = $this->wikiSite->getWiki();
			$self = $this;
			$needsBuilt = function($path) use($dist, $self, $wiki){
				//-! misses non-page, symfony paths
				//-! this getting path logic is indirect, recreating logic that WikiSite has to do.  WikiSite or Wiki should provide method to get the path directly
				$srcPath = $path;
				if(substr($srcPath, 0, 1) === '/'){
					$srcPath = substr($srcPath, 1);
				}
				if(empty($srcPath)){
					$srcPath = 'index';
				}
				$extension = pathinfo($srcPath, PATHINFO_EXTENSION);
				$srcPath = $extension ? substr($srcPath, 0, -1 * (strlen($extension) + 1)) : $srcPath;
				$srcPath = $wiki->getPageFilePath($srcPath);
				if(!file_exists($srcPath)){
					return true;
				}
				$destPath = $path;
				if($destPath === '/'){
					$destPath = '/index.html';
				}elseif(!$extension){
					$destPath .= '.html';
				}
				//-# force build index.html because it seemed to disappear on alternate runs otherwise
				$isMain = $destPath === '/index.html';
				$destPath = $self->getDistPath($dist) . $destPath;
				if($isMain){
					return true;
				}
				return $self->doesFileNeedBuilt($destPath, $srcPath);
			};
			foreach($paths as $key=> $path){
				if(!$needsBuilt($path)){
					unset($paths[$key]);

					//--must exclude dest from rsync so that it doesn't get removed by task for not being part of build
					if(pathinfo($path, PATHINFO_EXTENSION)){
						$exclude[] = $path;
					}else{
						$exclude[] = $path . '.html';
					}
				}
			}
		}

		//---add single format other paths
		$paths[] = $this->router->generate('public_app_manifest');
		$paths[] = $this->router->generate('public_bing_verification');
		$paths[] = $this->router->generate('public_google_verification');
		// $paths[] = $this->router->generate('public_proxy_service_worker');

		//--build
		//-! for certain targets eg github pages, we will need to generate redirect files for aliases
		$task = new StaticWebTask(
			$this->getStaticPageCrawler(),
			$this->getDistPath($dist),
			[
				//-! should come up with list from building these elsewhere?
				'exclude'=> $exclude,
				'paths'=> $paths,
			]
		);
		$task->do();
		//-! should task return paths?
		}

		$this->markStaticCacheLast($dist);
		TMSite::setIsBuild(false);
		if(isset($origKernel)){
			$app->setEnvironment($origEnv);
			$app->setKernel($origKernel);
		}
		return $paths;
	}
	protected function getStaticPageCrawler(){
		$host = $this->canonicalHost;
		return new Crawler([
			// 'client'=> 'php ' . __DIR__ . '/../bin/console web:request',
			'client'=> function($path) use($host){
				$app = TMSite::getApp();
				$syResponse = $app->getResponse(Request::create($path, 'GET', [], [], [], [
					'HTTP_HOST'=> $host,
					'HTTPS'=> 'on',
				]));
				$headers = [];
				foreach($syResponse->headers as $key=> $value){
					foreach($value as $subValue){
						$headers[] = $key . ': ' . $subValue;
					}
				}
				$response = new Response($syResponse->getContent(), $syResponse->getStatusCode(), $headers);
				return $response;
			},
			'follow'=> false,
		]);
	}

	/*=====
	==paths
	=====*/
	public function getAssetsDest($dist = 'public'){
		return $this->getDistPath($dist) . $this->assetsRoot;
	}
	public function getDistPath($dist = 'public'){
		if($dist === 'prod'){
			$dist = 'public';
		}
		return $this->buildPath . '/' . $dist;
	}
	public function getFontsDistPath($dist = 'public'){
		return $this->getAssetsDest($dist) . '/' . $this->fontsDest;
	}
	public function getSvgDistPath($dist = 'public'){
		return $this->getAssetsDest($dist) . '/' . $this->svgsDest;
	}
	public function getScriptsPath(){
		if(substr($this->scriptsPath, 0, 1) !== '/'){
			return $this->projectPath . '/' . $this->scriptsPath;
		}else{
			return $this->scriptsPath;
		}
	}
	public function getScriptsDistPath($dist = 'public'){
		return $this->getAssetsDest($dist) . '/' . $this->scriptsDest;
	}
	public function getStylesPath(){
		if(substr($this->stylesPath, 0, 1) !== '/'){
			return $this->projectPath . '/' . $this->stylesPath;
		}else{
			return $this->stylesPath;
		}
	}
	public function getStylesDistPath($dist = 'public'){
		return $this->getAssetsDest($dist) . '/' . $this->stylesDest;
	}
	protected function getDistCachePath(string $dist = 'public', bool $create = false){
		$path = $this->buildPath . '/.cache/' . $dist;
		if($create && !is_dir($path)){
			shell_exec('mkdir -p ' . escapeshellarg($path));
		}
		return $path;
	}
	protected function getStaticCacheLastPath(string $dist = 'public'){
		return $this->getDistCachePath($dist) . '/static-last';
	}
	protected function markStaticCacheLast(string $dist = 'public'){
		$this->getDistCachePath($dist, true);
		return shell_exec('touch ' . escapeshellarg($this->getStaticCacheLastPath($dist)));
	}

	/*=====
	==helpers
	=====*/
	protected function doesFileNeedBuilt($dest, $src, $opts = []){
		if(!file_exists($dest)){
			return true;
		}
		if(!file_exists($src)){
			return false;
		}
		if(is_dir($dest)){
			$findOpts = $opts['destFind'] ?? '';
			$var = exec('find ' . $dest . ' ' . $findOpts . ' -type f -printf "%T@ %p\n" | sort -n | tail -1');
			$var = explode(' ', $var)[0];
			$destMod = (int) $var;
		}else{
			$destMod = filemtime($dest);
		}
		if(is_dir($src)){
			$findOpts = $opts['srcFind'] ?? '';
			$var = exec('find ' . $src . ' ' . $findOpts . ' -type f -printf "%T@ %p\n" | sort -n | tail -1');
			$var = explode(' ', $var)[0];
			$srcMod = (int) $var;
		}else{
			$srcMod = filemtime($src);
		}
		return $destMod < $srcMod;
	}
	protected function modifyCommandToOutputSizes(string $command, string $file, string $name){
		$command .= " && echo '{$name}: full size:' `cat {$file} | wc -c` 'gzip size:' `gzip -c {$file} | wc -c`";
		if(file_exists($file)){
			$command = "ORIG=$(cat {$file} | wc -c || echo 0); ORIGGZIP=$(gzip -c {$file} | wc -c || echo 0) && {$command} ', orig:' \$ORIG ' gzip:' \$ORIGGZIP ";
		}
		return $command;
	}
	protected function recursiveGlob($pattern, $flags = 0){
		//-@http://stackoverflow.com/a/17161106/1139122
		$files = glob($pattern, $flags);
		foreach(glob(dirname($pattern) . '/*', GLOB_ONLYDIR | GLOB_NOSORT) as $dir){
			$files = array_merge($files, $this->recursiveGlob($dir . '/' . basename($pattern), $flags));
		}
		return $files;
	}
}
