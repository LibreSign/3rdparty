<?php

namespace OCA\Libresign\Vendor\Mpdf\Container;

interface ContainerInterface
{
    public function get($id);
    public function has($id);
}
