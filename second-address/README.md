# second-address

Lets the panel work under a second domain name next to its main one.

The panel builds every link from one address. Opened under another name, the page stays on a loading circle. With this add-on, a request that came in under a name on the list uses that name. Names not on the list are ignored.

The list is in `backend/hooks/boot.php`. Your web server and DNS must also know the second name.
