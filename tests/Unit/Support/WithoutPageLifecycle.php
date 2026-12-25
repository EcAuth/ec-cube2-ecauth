<?php

namespace EcAuthLogin2\Tests\Unit\Support;

/**
 * 本体のページクラスを、DB やプラグインの読み込みなしで作るためのもの。
 */
trait WithoutPageLifecycle
{
    public function __construct()
    {
    }

    public function __destruct()
    {
    }
}
