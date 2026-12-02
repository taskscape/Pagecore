INSERT INTO `wp_posts` (`ID`, `post_date`, `post_content`, `post_title`, `post_status`, `post_name`, `menu_order`, `post_type`) VALUES
(1,'2026-01-01','<p>First article.</p>','First article','publish','resume',0,'post'),
(2,'2026-01-01','<p>Second article.</p>','Second article','publish','r%c3%a9sum%c3%a9',0,'post'),
(3,'2026-01-01','<p>A page.</p>','About us','publish','about%20us',0,'page'),
(4,'2026-01-01','<p>Private article.</p>','Private article','private','private',0,'post'),
(5,'2026-01-01','','', 'publish','',1,'nav_menu_item'),
(6,'2026-01-01','','About','publish','',2,'nav_menu_item'),
(7,'2026-01-01','','Private','publish','',3,'nav_menu_item');
INSERT INTO `wp_terms` VALUES (10,'Main menu','main-menu',0);
INSERT INTO `wp_term_taxonomy` VALUES (11,10,'nav_menu','',0,3);
INSERT INTO `wp_term_relationships` VALUES (5,11,0),(6,11,0),(7,11,0);
INSERT INTO `wp_postmeta` VALUES
(1,5,'_menu_item_object_id','2'),(2,5,'_menu_item_object','post'),(3,5,'_menu_item_type','post_type'),
(4,6,'_menu_item_object_id','3'),(5,6,'_menu_item_object','page'),(6,6,'_menu_item_type','post_type'),
(7,7,'_menu_item_object_id','4'),(8,7,'_menu_item_object','post'),(9,7,'_menu_item_type','post_type');
