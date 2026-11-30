<?php
$coverTitle=mb_strtolower(($item['section_title']??'').' '.$item['title']);
$coverIcon='tutorials';
foreach(['venta'=>'ventas','inventario'=>'inventario','compra'=>'compras','contabilidad'=>'contabilidad','contacto'=>'contactos','restaurante'=>'restaurante','configura'=>'ajustes'] as $word=>$icon){
    if(str_contains($coverTitle,$word)){$coverIcon=$icon;break;}
}
?>
<span class="tutorial-cover cover-tone-<?= (int)$item['id'] % 4 ?>" aria-hidden="true">
    <span class="tutorial-cover-eyebrow">APRENDE CON KONTA</span>
    <span class="tutorial-cover-icon"><?= kontaIcon($coverIcon) ?></span>
    <span class="tutorial-cover-bottom"><span><?= isset($item['source_type'])?'Video tutorial':'Guías paso a paso' ?></span><span class="tutorial-cover-play">▷</span></span>
</span>
