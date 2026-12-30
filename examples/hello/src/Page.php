<?php

namespace Hello;

class Page
{
    public function render(string $name): string
    {
        // phxl-pack.php sees this path and packs the template
        $html = file_get_contents(__DIR__ . '/../templates/page.html');
        return strtr($html, ['{name}' => htmlspecialchars($name), '{file}' => __FILE__]);
    }
}
