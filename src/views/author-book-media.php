<?php
declare(strict_types=1);
function book_genres_fields(array $selected):void{
 $e=static fn($v)=>htmlspecialchars((string)$v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
 ?><fieldset class="book-genres"><legend>Genres littéraires</legend><p class="field-help">Sélectionnez un ou plusieurs genres.</p>
 <?php foreach(AuthorBookMedia::GROUPS as $group=>$genres):$n=count(array_intersect(array_keys($genres),$selected));?><details<?= $n?' open':''?>><summary><?= $e($group) ?><?= $n?' ('.$n.')':''?></summary><div class="book-genre-grid"><?php foreach($genres as $key=>$label):?><label class="check-row"><input type="checkbox" name="genres[]" value="<?= $e($key) ?>" <?=in_array($key,$selected,true)?'checked':''?>> <span><?= $e($label) ?></span></label><?php endforeach;?></div></details><?php endforeach;?>
 </fieldset><?php
}
function book_genres_display(string $keys):void{
 $labels=AuthorBookMedia::genreLabels($keys);if(!$labels)return;
 ?><ul class="book-genre-tags" aria-label="Genres littéraires"><?php foreach($labels as $label):?><li><?= htmlspecialchars($label,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8') ?></li><?php endforeach;?></ul><?php
}
function book_qr_downloads(int $id,bool $preview=false):void{?>
 <div class="book-qr"><h3>QR code du livre</h3><?php if($preview):?><img src="/livre-media.php?id=<?= $id ?>&amp;type=png&amp;preview=1" width="172" height="172" alt="QR code vers la fiche du livre"><?php endif;?>
 <div class="author-book-actions"><a class="button-link secondary" href="/livre-media.php?id=<?= $id ?>&amp;type=png">Télécharger PNG</a><a class="button-link secondary" href="/livre-media.php?id=<?= $id ?>&amp;type=svg">Télécharger SVG</a></div></div><?php
}

/** A typographic cover is also used for older listings that have no image. */
function book_cover_display(array $book,bool $detail=false):void{
 $title=htmlspecialchars((string)$book['title'],ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
 $class='book-cover'.($detail?' book-cover-detail':'');
 if(!empty($book['has_cover'])){?><img class="<?= $class ?>" src="/livre-media.php?id=<?= (int)$book['id'] ?>&amp;type=cover" alt="Couverture de <?= $title ?>" loading="lazy"><?php }
 else{?><div class="<?= $class ?> book-cover-placeholder<?= mb_strlen((string)$book['title'])>110?' book-cover-placeholder--long':'' ?>" aria-hidden="true"><span><?= $title ?></span></div><?php }
}
