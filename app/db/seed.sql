-- Seed data (demo)

INSERT INTO users (nick, contact, password_hash, role)
VALUES
  ('lubluKoshek', 'test@example.com', '$2y$10$qVL6cTH5Otsh3iPy5zOMVenYh4aMpdZ3/ERXClho17dFHVQTouAke', 'user'),
  ('catOwner2', 'owner2@example.com', '$2y$10$IPdFeXcDHSK8OvxhmvzrJO0z929qSmIwiQFGijzsCQDp.4ocJx7gO', 'user'),
  ('admin', 'admin@catclub.ru', '$2y$10$jwRjNBtVwwxhoqbgerKKSucRNQ2LmOIR9P4URK2HWDIOcvpuUZRAO', 'admin'),
  ('moderator', 'moderator@catclub.ru', '$2y$10$yiPo6f94hZ4tfsX7spEUmupmgSKfldf9Og.inPdIL0x17ieZTOeXy', 'moderator')
ON CONFLICT (nick) DO NOTHING;

-- Пароли демонстрационных учётных записей:
-- admin / Admin12345, moderator / Moder12345,
-- lubluKoshek / User12345, catOwner2 / CatOwner12345.

INSERT INTO pets (owner_id, name, breed, age, photo_url, story)
SELECT u.id, 'Сэр Николас I', 'Сиамская кошка', 9,
  '/uploads/demo-cat-1.jpg',
  'Сэр Николас — барон фон ободранных обоев.'
FROM users u WHERE u.nick='lubluKoshek'
ON CONFLICT DO NOTHING;

INSERT INTO topics (title, slug)
VALUES
  ('Питание', 'pitaniye'),
  ('Юмор', 'yumor')
ON CONFLICT DO NOTHING;

INSERT INTO posts (user_id, topic_id, title, body, photo_url)
SELECT u.id, t.id, 'Мой кот любит бананы!', 'Внезапно оказалось, что мой кот обожает бананы.', '/uploads/demo-cat-1.jpg'
FROM users u, topics t
WHERE u.nick='lubluKoshek' AND t.slug='yumor'
ON CONFLICT DO NOTHING;

INSERT INTO events (title, body, place, starts_at, ends_at)
VALUES
  ('Встреча клуба в парке', 'Неформальная встреча владельцев и питомцев.', 'г. Омск, парк «Зелёный остров»', NOW() + INTERVAL '3 day', NOW() + INTERVAL '3 day' + INTERVAL '2 hours')
ON CONFLICT DO NOTHING;

