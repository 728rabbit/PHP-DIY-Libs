$publisher = new \App\Libs\meta\MetaImagePublisher(
	'EAGml5...',
	'1477214898813576',
	'17841461240922537',
	'v27.0'
);

// Your property listing copy
$message = "your content here";

// Single image
/*$result1 = $publisher->publish($message, [
	'https://upa88.com/cache/6c991949f4f40ab41a75ec139151b1cb.jpg'
]);*/

// Multiple images (recommended 2–10)
$result = $publisher->publish($message, [
	'https://example.com/3dfabfe0d5b7b61ee753bf4f9b0d562c.jpg',
	'https://example.com/abdde6504f9a27fe9c33e94aba17def8.jpg',
	'https://example.com/ea650f094da5dbba6152ee1d7e378e76.jpg',
]);

// Inspect results
print_r($result);
if (!empty($publisher->getLastError())) {
	print_r($publisher->getLastError());
}
