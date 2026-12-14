<?php
namespace EasyTransacWoo\Blocks;

final class BlockCheckoutSepa extends BlockCheckoutBase {
    protected $name   = 'easytransac-sdd';
    protected $subkey = 'sepa';
    protected $title  = 'Prélèvement SEPA';
}
