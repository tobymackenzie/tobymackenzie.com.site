<?php
namespace PublicApp;

//--configure paths
const APP_DIR = __DIR__ . '/..';
require(APP_DIR . '/vendor/autoload.php');
return TMSite::getApp();
