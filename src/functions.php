<?php

use Leaf\Auth;
use Leaf\Config;

if (!function_exists('auth') && class_exists('Leaf\App')) {
    /**
     * Return the leaf auth object
     *
     * @return Leaf\Auth
     */
    function auth()
    {
        if (!(Config::getStatic('auth'))) {
            Config::singleton('auth', function () {
                return new Auth();
            });

            // a worker reuses this object for every request: never let one
            // visitor's user reach the next
            if (\defined('LEAF_WORKER') && \LEAF_WORKER && \method_exists('Leaf\App', 'onWorkerRequest')) {
                \Leaf\App::onWorkerRequest(function () {
                    Config::get('auth')->resetRequestState();
                });
            }
        }

        return Config::get('auth');
    }
}
