<?php
$active = '';
$page_title = 'Edit post';
View::render('layout/header', get_defined_vars());
?>
<header class="page-head"><div class="wrap">
  <div class="crumb"><a href="<?= htmlspecialchars(ds_user_profile_url($auth->user()['username'])); ?>">Profile</a> / <a href="index.php?route=post&amp;id=<?= $id; ?>">Post #<?= $id; ?></a> / Edit</div><h1>Edit post</h1>
</div></header>
<div class="stripe-bar" aria-hidden="true"></div>
<section class="page-body"><div class="wrap upload-wrap">
  <?php if (!empty($errors)): ?><div class="form-errors"><ul><?php foreach ($errors as $err): ?><li><?= htmlspecialchars($err); ?></li><?php endforeach; ?></ul></div><?php endif; ?>
  <?php if ($notice !== ''): ?><div class="form-success"><?= htmlspecialchars($notice); ?></div><?php endif; ?>
  <form method="post" action="index.php?route=edit-post&amp;id=<?= $id; ?>" enctype="multipart/form-data" class="upload-layout">
    <?= Csrf::field(); ?>
    <div class="upload-photo"><div class="field"><div class="dropzone has-preview" id="dropzone">
      <img id="dropzonePreview" src="<?= htmlspecialchars(ds_post_image_url(ds_post_view($row))); ?>" alt="Current post image preview"><div class="icon">&#8593;</div>
      <h3>Drag a replacement here, or click to browse</h3><p>JPG, PNG, or WEBP &middot; optimized on upload &middot; <span id="fileName">current image</span></p>
      <input type="file" name="photo" id="fileInput" accept="image/png,image/jpeg,image/webp" style="display:none;">
    </div></div></div>
    <div class="upload-fields">
      <div class="field"><label for="title">Title</label><input type="text" id="title" name="title" maxlength="150" required value="<?= htmlspecialchars($title); ?>"><p class="field-hint">Up to 150 characters. Required.</p></div>
      <div class="field"><label for="caption">Caption</label><textarea id="caption" name="caption" rows="6" maxlength="750" placeholder="Tell the story behind the fit..."><?= htmlspecialchars($caption); ?></textarea><p class="field-hint">Up to 750 characters. Optional.</p></div>
      <button type="submit" class="btn btn-solid" style="width:100%; justify-content:center; padding:16px;">Save changes</button>
      <a href="index.php?route=post&amp;id=<?= $id; ?>" class="btn" style="width:100%; justify-content:center; margin-top:14px;">Cancel</a>
    </div>
  </form>
</div></section>
<?php View::render('layout/footer', get_defined_vars()); ?>
