<?php declare(strict_types = 1);
/**
 * layout.json: sem este view explicito a action roda inteira e devolve
 * tela em branco, sem erro e sem log.
 * @var array $data
 */
if (array_key_exists('main_block', $data)) {
    echo $data['main_block'];
}
