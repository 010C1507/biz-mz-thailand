import re,json,urllib.parse,subprocess,sys
S="https://grey-penguin-791157.hostingersite.com"
def save(data):
    h=subprocess.run(['curl','-s','-b','/root/wp/cj.txt',S+'/wp-admin/customize.php'],capture_output=True,text=True).stdout
    m=re.search(r'_wpCustomizeSettings\s*=\s*',h); d,_=json.JSONDecoder().raw_decode(h[m.end():])
    body=urllib.parse.urlencode({"action":"customize_save","wp_customize":"on","customize_theme":"colormag","nonce":d['nonce']['save'],"customize_preview_nonce":d['nonce']['preview'],"customize_changeset_uuid":d['changeset']['uuid'],"customize_changeset_status":"publish","customize_changeset_data":json.dumps({k:{"value":v} for k,v in data.items()})})
    open('/tmp/csbody.txt','w').write(body)
    r=subprocess.run(['curl','-s','-b','/root/wp/cj.txt',S+'/wp-admin/admin-ajax.php','--data','@/tmp/csbody.txt'],capture_output=True,text=True).stdout
    return r[:200]
if __name__=='__main__':
    print(save(json.load(open(sys.argv[1]))))
