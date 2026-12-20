import numpy as np, math
from PIL import Image, ImageDraw, ImageFont, ImageFilter
W,H=1600,540
F='/tmp/fonts/'
clean=Image.open('/tmp/w/clean.png').convert('RGB')
s=0.70
cl=clean.resize((round(1600*s),round(960*s)),Image.LANCZOS)
# cars in scaled coords: x 130-994, y 294-462
dx=W-994-40; dy=-62
# background: stretch left strip of clean (no cars) across
strip=cl.crop((0,0,90,cl.height)).resize((W,cl.height),Image.BICUBIC)
bg=Image.new('RGB',(W,H)); bg.paste(strip,(0,dy))
bg=bg.filter(ImageFilter.GaussianBlur(6))
# car layer with feathered left edge
layer=Image.new('RGB',(W,H)); layer.paste(cl,(dx,dy))
mask=np.zeros((H,W),np.float32)
x=np.arange(W); a=np.clip((x-dx)/140.0,0,1); a=a*a*(3-2*a)
mask[:]=a
bg=Image.composite(layer,bg,Image.fromarray((mask*255).astype(np.uint8)))
# readability overlay: dark navy from left
ov=np.zeros((H,W,4),np.uint8); ov[...,0]=8; ov[...,1]=16; ov[...,2]=44
t=np.clip(1-(x-380)/420.0,0,1); t=t*t*(3-2*t)
al=(0.82*t*255).astype(np.uint8)
ov[...,3]=al[None,:]
# subtle top/bottom vignette
yy=np.arange(H)[:,None]
vig=np.clip((0.35*(np.abs(yy-H/2)/(H/2))**2)*255,0,255)
ov[...,3]=np.maximum(ov[...,3],vig.astype(np.uint8))
img=Image.alpha_composite(bg.convert('RGBA'),Image.fromarray(ov,'RGBA'))
d=ImageDraw.Draw(img)
def font(name,size,w=None):
    f=ImageFont.truetype(F+name,size,layout_engine=ImageFont.Layout.RAQM)
    if w: f.set_variation_by_axes([w])
    return f
X=72
# Mercedes star
cx,cy,r=X+30,78,30
d.ellipse((cx-r,cy-r,cx+r,cy+r),outline='white',width=3)
ri=r-5
pts=[]
for k in range(3):
    ang=math.radians(-90+120*k)
    pts.append((cx+ri*math.cos(ang),cy+ri*math.sin(ang)))
    a2=math.radians(-90+120*k+60)
    pts.append((cx+ri*0.16*math.cos(a2),cy+ri*0.16*math.sin(a2)))
d.polygon(pts,fill='white')
WHITE=(255,255,255); SOFT=(214,224,245); GOLD=(240,214,160)
hf=font('Cormorant.ttf',62,500)
d.text((X,128),'Redefine the Symbol of Success.',font=hf,fill=WHITE,features=['lnum'])
d.text((X,202),'นิยามความสำเร็จใหม่คือตัวคุณ',font=font('Sarabun-Light.ttf',34),fill=SOFT)
d.line((X,268,X+90,268),fill=GOLD,width=3)
d.text((X,284),'พบข้อเสนอพิเศษแห่งปี',font=font('Sarabun-SemiBold.ttf',30),fill=WHITE)
sm=font('Sarabun-Medium.ttf',24); bigl=font('Sarabun-SemiBold.ttf',34)
d.text((X,342),'รับส่วนลด',font=sm,fill=SOFT)
d.text((X,366),'สูงสุด',font=bigl,fill=WHITE)
nf=font('Cormorant.ttf',104,600)
nx=X+100
d.text((nx,312),'510,000',font=nf,fill=WHITE,features=['lnum'])
bb=d.textbbox((nx,312),'510,000',font=nf,features=['lnum'])
d.text((bb[2]+14,372),'บาท*',font=font('Sarabun-Medium.ttf',32),fill=WHITE)
df=font('Sarabun-Medium.ttf',25)
d.text((X,444),'2 - 13 ธ.ค. 2569  ·  Motor Expo 2026',font=font('Sarabun-SemiBold.ttf',25),fill=GOLD)
d.text((X,476),'อิมแพ็ค ชาเลนเจอร์ ฮอลล์ 1 เมืองทองธานี',font=df,fill=WHITE)
d.text((W-330,H-30),'*เงื่อนไขเป็นไปตามที่บริษัทฯ กำหนด',font=font('Sarabun-Regular.ttf',16),fill=(225,228,240))
img.convert('RGB').save('/tmp/w/banner.jpg',quality=90,optimize=True,progressive=True)
print(bb)
