<?php

/*
 * EcAuthLogin2 会員のパスキー: パスキーによる本人確認の開始
 * Copyright (C) 2026 EcAuth
 *
 * This library is free software; you can redistribute it and/or
 * modify it under the terms of the GNU Lesser General Public
 * License as published by the Free Software Foundation; either
 * version 2.1 of the License, or (at your option) any later version.
 */

require_once realpath(__DIR__ . '/../..') . '/require.php';
require_once PLUGIN_UPLOAD_REALDIR . 'EcAuthLogin2/data/class/pages/ecauth/LC_Page_EcAuthLogin2_CustomerPasskeyApi.php';

$objPage = new LC_Page_EcAuthLogin2_CustomerPasskeyApi('reauth-options');
$objPage->init();
$objPage->process();
