{{--
    The hall screen's look in this app. Empty: the plain dark or light one (screen/show.blade.php).
    An app puts its own file here (resources/views/vendor/event/screen/look.blade.php): a <style> that
    sets the colours (the variables at the top of base.blade.php; also for data-theme="light"), a
    background, its name at the foot, window.drawQrCode = (box, address) => … for its own QR code, and
    window.ratingFaces = {1: [addresses of pictures], … 5: […]} for its own faces.
--}}
