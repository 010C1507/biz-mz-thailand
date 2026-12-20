# usage: post_form.py page.html group_id json_rows  -> posts form, prints redirect
import sys,re,json,subprocess,html
page=open(sys.argv[1]).read(); gid=sys.argv[2]; rows=json.loads(sys.argv[3])
forms=re.findall(r'<form class="mzb-card".*?</form>',page,re.S)
f=[x for x in forms if 'name="group_id" value="%s"'%gid in x][0]
nonce=re.search(r'name="_wpnonce" value="([^"]+)"',f).group(1)
args=['curl','-s','-b','/root/wp/cj.txt','-o','/root/wp/last.html','-w','%{http_code} %{redirect_url}',
 '--data-urlencode','action=mz_banners_save','--data-urlencode','group_id='+gid,'--data-urlencode','_wpnonce='+nonce,
 '--data-urlencode','_wp_http_referer=/wp-admin/admin.php?page=mz-banners']
for i,r in enumerate(rows):
  for k,v in r.items(): args+=['--data-urlencode','slides[%d][%s]=%s'%(i,k,v)]
args.append('https://grey-penguin-791157.hostingersite.com/wp-admin/admin-post.php')
print(subprocess.run(args,capture_output=True,text=True).stdout)
