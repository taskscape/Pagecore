INSERT INTO `wp_posts` (`ID`, `post_date`, `post_content`, `post_title`, `post_status`, `post_password`, `post_name`, `guid`, `menu_order`, `post_type`) VALUES
(1,'2026-01-01','<img src="/wp-content/uploads/root.jpg" alt="Root attachment"> <img src="/wp-content/uploads/2026/photo%232.jpg" alt="Number sign"> <img src="/wp-content/uploads/2026/space%20name.jpg" alt="Space in filename"> [vc_single_image image="21"]','Public post','publish','','public-post','',0,'post'),
(2,'2026-01-01','Protected post body <img src="/wp-content/uploads/private-only.jpg">','Protected post title','publish','fixture-post-password','protected-post','',0,'post'),
(3,'2026-01-01','Protected page body','Protected page title','publish','fixture-page-password','protected-page','',0,'page'),
(4,'2026-01-01','Public page body','Public page','publish',NULL,'public-page','',0,'page'),
(5,'2026-01-01','','Public','publish','','','',1,'nav_menu_item'),
(6,'2026-01-01','','Protected post title','publish','','','',2,'nav_menu_item'),
(7,'2026-01-01','','Protected page title','publish','','','',3,'nav_menu_item'),
(20,'2026-01-01','','Featured attachment','inherit','','','',0,'attachment'),
(21,'2026-01-01','','GUID attachment','inherit','','','https://example.test/wp-content/uploads/2026/guid%232.jpg',0,'attachment');
INSERT INTO `wp_terms` VALUES (10,'Main menu','main-menu',0);
INSERT INTO `wp_term_taxonomy` VALUES (11,10,'nav_menu','',0,3);
INSERT INTO `wp_term_relationships` VALUES (5,11,0),(6,11,0),(7,11,0);
INSERT INTO `wp_postmeta` VALUES
(1,5,'_menu_item_object_id','1'),(2,5,'_menu_item_object','post'),(3,5,'_menu_item_type','post_type'),
(4,6,'_menu_item_object_id','2'),(5,6,'_menu_item_object','post'),(6,6,'_menu_item_type','post_type'),
(7,7,'_menu_item_object_id','3'),(8,7,'_menu_item_object','page'),(9,7,'_menu_item_type','post_type'),
(10,1,'_thumbnail_id','20'),(11,20,'_wp_attached_file','2026/camera%20.jpg');
